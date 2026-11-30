<?php

namespace App\Modules\Attendance\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Attendance\Models\AttendanceDay;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Audit\Domain\AuditRecorder;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Domain\Scopes\AccessSubject;
use App\Modules\Identity\Domain\Scopes\ClassScope;
use App\Modules\Identity\Domain\Scopes\WingScope;
use App\Modules\Identity\Models\User;
use App\Modules\Leave\Domain\StudentLeaveDays;
use App\Modules\People\Domain\Electives;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\PeriodOwners;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;

/**
 * A section's register for a date (and a period in period mode): who may
 * mark it, when, and what happens.
 *
 *  - Everyone starts present; approved holidays close the day (H) and
 *    approved student leave fills LV (Leave\Domain\StudentLeaveDays)
 *    unless the teacher marks something else.
 *  - Daily mode: the Class Mentor (or anyone with class, wing or school
 *    scope) marks period 0 with P, A, L or HD.
 *  - Period mode (decision 0020): periods 1..N with P, A or L. A period is
 *    marked by its timetabled subject teacher or the arranged substitute;
 *    by the section's Class Mentor only when nobody covers it (no teacher
 *    in force, or that teacher on leave with no substitute); by the office
 *    (Clerk, the wing's Vice Principal, Principal) always. With no
 *    timetable in force, subject teachers mark any period of a section
 *    they teach, and the mentor and the office any period. On an approved
 *    half day only the first half_day_periods periods are held.
 *  - An elective period lists only the students who take the elective
 *    (decision 0021, rollFor); its % figures count only their periods.
 *  - Until the edit window closes (school start, or the period's bell in
 *    period mode, + edit_window_hours) the marker changes it freely.
 *  - After the window, a change needs the office (attendance.edit_after_window)
 *    and a reason.
 *  - A past register never marked is a late entry from the paper register:
 *    its own marker may enter it within late_entry_days, with a reason (and
 *    a photo of the page if they like). Past that limit only the office
 *    may, with a reason. A late entry never overwrites a marked register.
 *  - A save keeps the marks of students outside the saver's roll (another
 *    marker's), so an elective teacher never wipes the mentor's marks.
 *  - Every save is audited (with the reason). Parents are told: in daily
 *    mode once a day; in period mode once per run of consecutive missed
 *    periods, naming the period and subject (absent from the first period
 *    on is one "absent today" notice), never twice for the same period,
 *    never for approved leave (notifyMissedPeriods).
 */
class AttendanceRegister
{
    public function __construct(
        private readonly AttendanceSettings $settings,
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
        private readonly StudentLeaveDays $leave,
        private readonly Electives $electives,
    ) {}

    /**
     * The register screen's data.
     *
     * @return array<string, mixed>
     */
    public function day(User $user, Section $section, string $date, int $period): array
    {
        $period = $this->checkPeriod($period, $date);
        $this->assertMayView($user, $section, $date, $period);
        $existing = $this->find($section, $date, $period);
        $holiday = CalendarEvent::holidayOn($date);
        $halfDay = CalendarEvent::halfDayOn($date);
        $students = $this->rollFor($user, $section, $date, $period);
        $marks = $existing?->statusByStudent() ?? [];
        $onLeave = $holiday === null ? $this->leave->onLeave(array_column($students, 'id'), $date) : [];
        $periodMode = $this->settings->periodMode();

        return [
            'section' => ['id' => (string) $section->getKey(), 'label' => $section->label],
            'date' => $date,
            'period' => $period,
            'mode' => $this->settings->all()['student_mode'],
            'codes' => AttendanceDay::markable($periodMode),
            'holiday' => $holiday === null ? null : ['title' => $holiday->title],
            'half_day' => $halfDay === null ? null : ['title' => $halfDay->title, 'periods' => $this->settings->periodsOn($date)],
            // Period mode: how many periods are held that day and which are marked already.
            'periods_held' => $periodMode ? $this->settings->periodsOn($date) : null,
            'periods_marked' => $periodMode ? $this->markedPeriods($section, $date) : null,
            'marked' => $existing !== null,
            'marked_by' => $existing?->marked_by['name'] ?? null,
            'marked_at' => $existing?->marked_at->toIso8601String(),
            'late_entry' => $existing?->late_entry === null ? null : [
                'reason' => $existing->late_entry['reason'],
                'entered_by' => $existing->late_entry['entered_by']['name'] ?? null,
                'entered_at' => $existing->late_entry['entered_at'],
                'has_photo' => is_string($existing->late_entry['photo_path'] ?? null),
                'by_office' => (bool) ($existing->late_entry['by_office'] ?? false),
            ],
            'source' => $existing?->source,
            'day_id' => $existing === null ? null : (string) $existing->getKey(),
            'rules' => $this->rules($user, $section, $date, $existing, $holiday !== null, $period),
            // Period mode with a published timetable: the lesson, its teacher, any substitute, and whether nobody covers it.
            'lesson' => $period > 0 ? $this->lesson($section, $date, $period) : null,
            'students' => array_map(fn (array $s) => array_merge($s, [
                'status' => $holiday !== null ? 'H' : ($marks[$s['id']] ?? (in_array($s['id'], $onLeave, true) ? 'LV' : 'P')),
            ]), $students),
        ];
    }

    /**
     * @param  array<string, string>  $statuses  student id => P | A | L (| HD in daily mode); missing students stay present
     */
    public function save(User $user, Tenant $tenant, Section $section, string $date, int $period, array $statuses, ?string $reason, string $source = 'screen'): AttendanceDay
    {
        $period = $this->checkPeriod($period, $date);
        $existing = $this->find($section, $date, $period);
        $rules = $this->rules($user, $section, $date, $existing, CalendarEvent::holidayOn($date) !== null, $period);

        if (! $rules['can_save']) {
            throw new ApiException($rules['refusal'] ?? 'attendance_forbidden', $rules['refusal_message'] ?? 'You cannot mark this register.', $rules['refusal'] === 'future_date' || $rules['refusal'] === 'holiday' ? 422 : 403);
        }

        $reason = trim((string) $reason);
        if ($rules['needs_reason'] && mb_strlen($reason) < 5) {
            throw new ApiException('reason_required', $rules['reason_kind'] === 'late_entry'
                ? 'Say why this day is being entered late (for example "No internet on 3 December; entered from the paper register").'
                : 'Say why the register is being changed after the edit window.', 422);
        }

        $markable = AttendanceDay::markable($this->settings->periodMode());
        $roll = array_column($this->rollFor($user, $section, $date, $period), 'id');
        foreach ($statuses as $studentId => $status) {
            if (! in_array($studentId, $roll, true)) {
                throw new ApiException('student_not_in_section', 'One of the students is not in this section.', 422, ['student_id' => $studentId]);
            }
            if (! in_array($status, $markable, true)) {
                throw new ApiException('attendance_status_invalid', self::codesMessage($markable), 422, ['student_id' => $studentId]);
            }
        }

        // A child on approved leave is LV unless the teacher marked something else.
        $onLeave = $this->leave->onLeave($roll, $date);
        $entries = array_map(fn (string $id) => ['student_id' => $id, 'status' => $statuses[$id] ?? (in_array($id, $onLeave, true) ? 'LV' : 'P')], $roll);
        // Marks for students outside this person's roll stay as they were (another
        // marker's, e.g. the mentor's for the whole section before an elective teacher saves).
        foreach ($existing instanceof AttendanceDay ? $existing->entries : [] as $entry) {
            if (! in_array($entry['student_id'], $roll, true)) {
                $entries[] = ['student_id' => $entry['student_id'], 'status' => $entry['status']];
            }
        }
        $by = ['id' => (string) $user->getKey(), 'name' => $user->name];
        $year = AcademicYear::current();

        $day = AuditRecorder::withMeta(array_filter([
            'reason' => $reason !== '' ? $reason : null,
            'late_entry' => $rules['reason_kind'] === 'late_entry' ? true : null,
            'after_window' => $rules['reason_kind'] === 'late_edit' ? true : null,
            'source' => $source,
        ], fn ($v) => $v !== null), function () use ($existing, $section, $date, $period, $entries, $by, $year, $rules, $reason, $source): AttendanceDay {
            if ($existing instanceof AttendanceDay) {
                $existing->fill(['entries' => $entries, 'marked_by' => $by, 'marked_at' => now(), 'source' => $source])->save();

                return $existing;
            }

            return AttendanceDay::create([
                'section_id' => (string) $section->getKey(),
                'year_id' => $year instanceof AcademicYear ? (string) $year->getKey() : null,
                'date' => $date,
                'period' => $period,
                'wing' => $section->wing,
                'entries' => $entries,
                'marked_by' => $by,
                'marked_at' => now(),
                'source' => $source,
                'late_entry' => $rules['reason_kind'] === 'late_entry' ? [
                    'reason' => $reason,
                    'entered_by' => $by,
                    'entered_at' => now()->toIso8601String(),
                    'photo_path' => null,
                    'by_office' => $rules['office_only'],
                ] : null,
            ]);
        });

        $period > 0 ? $this->notifyMissedPeriods($tenant, $section, $day) : $this->notifyAbsences($tenant, $day);

        return $day;
    }

    /**
     * What this person may do with this register now.
     *
     * @return array{can_save: bool, needs_reason: bool, reason_kind: string|null, office_only: bool, window_closes_at: string, late_entry_until: string, refusal: string|null, refusal_message: string|null}
     */
    public function rules(User $user, Section $section, string $date, ?AttendanceDay $existing, bool $holiday, int $period = 0): array
    {
        $settings = $this->settings->all();
        $today = $this->settings->today();
        $closes = $this->settings->windowClosesAt($date, $period, $section->wing);
        $lateUntil = CarbonImmutable::parse($date, $this->settings->timezone())->addDays($settings['late_entry_days'])->toDateString();
        $subject = $this->subject($section);
        $marker = $this->mayMark($user, $subject, $settings['student_mode'], $section, $date, $period);
        $office = $this->isOffice($user, $subject);

        $result = fn (bool $can, bool $reason, ?string $kind, bool $officeOnly, ?string $refusal = null, ?string $message = null) => [
            'can_save' => $can, 'needs_reason' => $reason, 'reason_kind' => $kind, 'office_only' => $officeOnly,
            'window_closes_at' => $closes->toIso8601String(), 'late_entry_until' => $lateUntil,
            'refusal' => $refusal, 'refusal_message' => $message,
        ];

        if ($date > $today) {
            return $result(false, false, null, false, 'future_date', 'A register cannot be marked for a day that has not come yet.');
        }

        if ($holiday) {
            return $result(false, false, null, false, 'holiday', 'This day is a holiday in the school calendar.');
        }

        if (! $marker && ! $office) {
            return $period > 0 && $this->isMentor($user, $subject)
                ? $result(false, false, null, false, 'period_has_teacher', 'This period has its own teacher (or a substitute), who marks it. The Class Mentor marks a period only when nobody covers it.')
                : $result(false, false, null, false, 'attendance_forbidden', 'You cannot mark this section\'s register.');
        }

        // Already marked: free changes until the window closes, then the office with a reason.
        if ($existing instanceof AttendanceDay) {
            if ($this->settings->now()->lessThanOrEqualTo($closes) && $existing->late_entry === null) {
                return $result(true, false, null, false);
            }

            return $office
                ? $result(true, true, 'late_edit', true)
                : $result(false, true, 'late_edit', true, 'attendance_window_closed', 'The edit window for this register has closed. Ask the Clerk or the Principal to make the change, with a reason.');
        }

        // Never marked: today is ordinary marking; a past day is a late entry.
        if ($date === $today) {
            return $result(true, false, null, false);
        }

        if ($today <= $lateUntil && $marker) {
            return $result(true, true, 'late_entry', false);
        }

        return $office
            ? $result(true, true, 'late_entry', true)
            : $result(false, true, 'late_entry', true, 'late_entry_past_limit', "Days more than {$settings['late_entry_days']} days old can be entered only by the Clerk or the Principal, with a reason.");
    }

    /**
     * Daily mode needs class, wing or school scope. Period mode: see the
     * class comment (subject teacher or substitute, the mentor for an
     * uncovered period, the office always).
     */
    private function mayMark(User $user, AccessSubject $subject, string $mode, Section $section, string $date, int $period): bool
    {
        $allowed = $this->access->allows($user, 'attendance.mark', $subject);
        $scopes = $this->access->scopesFor($user, 'attendance.mark');
        $wide = $allowed && (in_array('school', $scopes, true) || (in_array('wing', $scopes, true) && app(WingScope::class)->covers($user, $subject)));

        if ($mode !== 'period') {
            return $wide || $this->isMentor($user, $subject);
        }

        if ($wide) {
            return true;
        }

        $owners = $period > 0 ? app(PeriodOwners::class)->staffIds($section, $date, $period) : null;
        if ($owners === null) {
            // No timetable in force: subject teachers of the section and the mentor, any period.
            return $allowed;
        }

        // A teacher on leave that day does not mark their period: it is uncovered, the mentor's.
        $uncovered = app(PeriodOwners::class)->uncovered($section, $date, $period);
        if (! $uncovered && $this->access->holds($user, 'attendance.mark') && in_array(PeriodOwners::staffIdOf($user), $owners, true)) {
            return true;
        }

        return $uncovered && $this->isMentor($user, $subject);
    }

    /** The section's Class Mentor (role key class_teacher, class scope). */
    private function isMentor(User $user, AccessSubject $subject): bool
    {
        return $this->access->allows($user, 'attendance.mark', $subject)
            && in_array('class', $this->access->scopesFor($user, 'attendance.mark'), true)
            && app(ClassScope::class)->covers($user, $subject);
    }

    /** The Clerk, the Principal (and Chief), the wing's Vice Principal. */
    private function isOffice(User $user, AccessSubject $subject): bool
    {
        return $this->access->allows($user, 'attendance.edit_after_window', $subject);
    }

    public function assertMayView(User $user, Section $section, ?string $date = null, int $period = 0): void
    {
        if ($this->access->allows($user, 'attendance.view', $this->subject($section)) || $this->access->allows($user, 'attendance.mark', $this->subject($section))) {
            return;
        }

        // A substitute opens the register of the period they cover.
        $owners = $date !== null && $period > 0 && $this->settings->periodMode() ? app(PeriodOwners::class)->staffIds($section, $date, $period) : null;
        if ($owners === null || ! $this->access->holds($user, 'attendance.mark') || ! in_array(PeriodOwners::staffIdOf($user), $owners, true)) {
            throw new ApiException('not_found', 'The record was not found.', 404);
        }
    }

    public function subject(Section $section): AccessSubject
    {
        return new class($section) implements AccessSubject
        {
            public function __construct(private readonly Section $section) {}

            public function accessFacts(): array
            {
                return ['section_id' => (string) $this->section->getKey(), 'wing' => $this->section->wing];
            }
        };
    }

    public function find(Section $section, string $date, int $period): ?AttendanceDay
    {
        return AttendanceDay::query()->where('section_id', (string) $section->getKey())->where('date', $date)->where('period', $period)->first();
    }

    /**
     * @return list<int>
     */
    public function markedPeriods(Section $section, string $date): array
    {
        return AttendanceDay::query()->where('section_id', (string) $section->getKey())->where('date', $date)->where('period', '>', 0)
            ->get()->map(fn (AttendanceDay $d) => $d->period)->sort()->values()->all();
    }

    /**
     * Period mode: the periods of a date expected to be marked, for each
     * section: every period held (periodsOn), or with a timetable in force
     * only the held periods that have a lesson that day (with or without a
     * teacher). A period without a lesson may still be marked.
     *
     * @param  list<string>  $sectionIds
     * @return array<string, list<int>> section id => periods
     */
    public function expectedPeriods(array $sectionIds, string $date, ?int $held = null): array
    {
        $held ??= $this->settings->periodsOn($date);
        $all = $held > 0 ? range(1, $held) : [];
        $lessons = app(PeriodOwners::class)->lessonPeriods($sectionIds, $date);

        $out = [];
        foreach ($sectionIds as $id) {
            $out[$id] = isset($lessons[$id]) ? array_values(array_intersect($all, $lessons[$id])) : $all;
        }

        return $out;
    }

    /**
     * The register's roll for a date and period (decision 0021):
     *
     *  - period mode, a lesson timetabled and covered: the students who take
     *    its subject (the whole section for a compulsory subject, only the
     *    takers for an elective), so the % figures count only their periods;
     *  - an uncovered period, no timetable, or daily mode: the whole section;
     *  - and whoever is not the period's own teacher (or substitute) sees
     *    only the students they reach: the office and the Class Mentor the
     *    whole section, a teacher of electives only their takers.
     *
     * @return list<array{id: string, name: string, roll_no: int|null, admission_no: string}>
     */
    public function rollFor(User $user, Section $section, string $date, int $period): array
    {
        $owners = app(PeriodOwners::class);
        $periodMode = $period > 0 && $this->settings->periodMode();
        $uncovered = $periodMode && $owners->uncovered($section, $date, $period);
        $subject = $periodMode && ! $uncovered ? ($owners->lesson($section, $date, $period)['subject_id'] ?? null) : null;
        $roll = $this->roll($section, $subject);

        // The period's own teacher (or substitute) gets its roll; not a teacher on leave, whose period is uncovered (the whole section).
        $staffIds = $periodMode && ! $uncovered ? $owners->staffIds($section, $date, $period) : null;
        if ($staffIds !== null && in_array(PeriodOwners::staffIdOf($user), $staffIds, true)) {
            return $roll;
        }

        $only = $this->electives->only($user, 'attendance.view', (string) $section->getKey());

        return $only === null ? $roll : array_values(array_filter($roll, fn (array $s) => in_array($s['id'], $only, true)));
    }

    /**
     * The section's students this year, by roll number. With a subject: only
     * those who take it (all of them for a compulsory subject, the takers
     * for an elective, decision 0021).
     *
     * @return list<array{id: string, name: string, roll_no: int|null, admission_no: string}>
     */
    public function roll(Section $section, ?string $subjectId = null): array
    {
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear) {
            return [];
        }

        $enrolments = Enrolment::query()->where('year_id', (string) $year->getKey())->where('section_id', (string) $section->getKey())->get()->keyBy('student_id');
        $ids = $enrolments->keys()->map(fn ($id) => (string) $id)->all();
        $takers = $subjectId === null ? null : $this->electives->takers((string) $section->getKey(), $subjectId);
        if ($takers !== null) {
            $ids = array_values(array_intersect($ids, $takers));
        }
        $students = Student::query()->whereIn('_id', $ids)->where('status', 'active')->get();

        return $students->map(fn (Student $s) => [
            'id' => (string) $s->getKey(),
            'name' => $s->name,
            'roll_no' => $enrolments[(string) $s->getKey()]->roll_no ?? null,
            'admission_no' => $s->admission_no,
        ])->sortBy([['roll_no', 'asc'], ['name', 'asc']])->values()->all();
    }

    /**
     * @param  list<string>  $codes
     */
    public static function codesMessage(array $codes): string
    {
        return in_array('HD', $codes, true)
            ? 'Use P (present), A (absent), L (late) or HD (half-day).'
            : 'Use P (present), A (absent) or L (late).';
    }

    /**
     * @return array{subject: string|null, subject_id: string|null, teacher: string|null, substitute: string|null, starts: string|null, ends: string|null, uncovered: bool}|null
     */
    private function lesson(Section $section, string $date, int $period): ?array
    {
        $owners = app(PeriodOwners::class);
        $lesson = $owners->lesson($section, $date, $period);

        return $lesson === null ? null : $lesson + ['uncovered' => $owners->uncovered($section, $date, $period)];
    }

    private function checkPeriod(int $period, string $date): int
    {
        $settings = $this->settings->all();

        if ($settings['student_mode'] === 'daily') {
            return 0;
        }

        if ($period < 1 || $period > $settings['periods_per_day']) {
            throw new ApiException('period_invalid', "Choose a period from 1 to {$settings['periods_per_day']}.", 422);
        }

        $held = $this->settings->periodsOn($date);
        if ($held > 0 && $period > $held) {
            throw new ApiException('period_not_held', "This is a half day: only periods 1 to {$held} are held.", 422, ['periods_held' => $held]);
        }

        return $period;
    }

    /** Daily mode: parents of students newly marked absent are told once per day; never for a child on approved leave. */
    private function notifyAbsences(Tenant $tenant, AttendanceDay $day): void
    {
        $absent = array_keys(array_filter($day->statusByStudent(), fn (string $s) => $s === 'A'));
        $already = AttendanceDay::query()->where('section_id', $day->section_id)->where('date', $day->date)->get()
            ->flatMap(fn (AttendanceDay $d) => $d->notified_absent)->unique()->all();
        $new = array_values(array_diff($absent, $already));
        // A child on approved leave that day is not told about, even when marked A (as in period mode).
        $new = $new === [] ? [] : array_values(array_diff($new, $this->leave->onLeave($new, $day->date)));

        if ($new === []) {
            return;
        }

        $late = $day->late_entry !== null || $day->date < $this->settings->today();
        $when = CarbonImmutable::parse($day->date)->format('j F');

        foreach (Student::query()->whereIn('_id', $new)->get() as $student) {
            $title = $late ? "{$student->name} was absent on {$when}" : "{$student->name} is marked absent today ({$when})";
            $this->tellParents($tenant, $student, $title, $day->date, 0);
        }

        AuditRecorder::muted(fn () => $day->forceFill(['notified_absent' => array_values(array_unique([...$day->notified_absent, ...$new]))])->save());
    }

    /**
     * Period mode: parents are told once per run of missed periods, never
     * twice for one period, and never for a child on approved leave that day
     * or one the day's daily register already told about (a school that
     * switched mode that day). Worked out again on every save of the day:
     *
     *  - A student's periods are the day's periods expected to be marked
     *    (expectedPeriods) plus any other marked ones, up to the periods
     *    held; a marked period without the student's entry (an elective
     *    they do not take) is not theirs and is skipped.
     *  - A run is consecutive periods of theirs marked A. A run with any
     *    period already told (notified_absent on that period's register) is
     *    told: its new periods are only recorded.
     *  - An untold run is told once its start is known: it starts at the
     *    student's first period ("absent today"), or the period before it is
     *    marked (P or L: "missed period N (subject)"), or that period is still
     *    unmarked after its edit window closed. Until then it waits, so marking
     *    periods out of order never tells one run twice; the save that marks
     *    the period before it tells it.
     */
    private function notifyMissedPeriods(Tenant $tenant, Section $section, AttendanceDay $day): void
    {
        $date = $day->date;
        $held = $this->settings->periodsOn($date);
        $registers = AttendanceDay::query()->where('section_id', $day->section_id)->where('date', $date)->get();
        $byPeriod = $registers->filter(fn (AttendanceDay $d) => $d->period > 0 && $d->period <= $held)->keyBy('period');
        $statuses = $byPeriod->map(fn (AttendanceDay $d) => $d->statusByStudent())->all();

        $candidates = [];
        foreach ($statuses as $marks) {
            foreach ($marks as $id => $status) {
                if ($status === 'A') {
                    $candidates[(string) $id] = true;
                }
            }
        }
        if ($candidates === []) {
            return;
        }

        $daily = $registers->first(fn (AttendanceDay $d) => $d->period === 0);
        $dailyTold = $daily instanceof AttendanceDay ? $daily->notified_absent : [];
        $skip = [...$this->leave->onLeave(array_keys($candidates), $date), ...$dailyTold];
        $candidates = array_values(array_diff(array_keys($candidates), $skip));
        if ($candidates === []) {
            return;
        }

        $periods = array_values(array_unique([...$this->expectedPeriods([(string) $section->getKey()], $date, $held)[(string) $section->getKey()], ...$byPeriod->keys()->map(fn ($p) => (int) $p)->all()]));
        sort($periods);
        $notified = $byPeriod->map(fn (AttendanceDay $d) => array_values($d->notified_absent))->all();
        $before = $notified;
        $now = $this->settings->now();
        $closed = fn (int $period) => $now->greaterThan($this->settings->windowClosesAt($date, $period, $section->wing));
        $when = CarbonImmutable::parse($date)->format('j F');
        $students = Student::query()->whereIn('_id', $candidates)->get()->keyBy(fn (Student $s) => (string) $s->getKey());

        foreach ($candidates as $id) {
            // The student's periods in order: [period, status or null while unmarked].
            $mine = [];
            foreach ($periods as $p) {
                if (! isset($statuses[$p])) {
                    $mine[] = [$p, null];
                } elseif (isset($statuses[$p][$id])) {
                    $mine[] = [$p, $statuses[$p][$id]];
                }
            }

            for ($i = 0; $i < count($mine); $i++) {
                if ($mine[$i][1] !== 'A') {
                    continue;
                }
                $start = $i;
                while ($i + 1 < count($mine) && $mine[$i + 1][1] === 'A') {
                    $i++;
                }
                $run = array_map(fn (array $m) => $m[0], array_slice($mine, $start, $i - $start + 1));
                $told = array_filter($run, fn (int $p) => in_array($id, $notified[$p], true)) !== [];

                if (! $told) {
                    $previous = $start > 0 ? $mine[$start - 1] : null;
                    if ($previous !== null && $previous[1] === null && ! $closed($previous[0])) {
                        continue;   // the period before is not marked yet: wait for it
                    }
                    $student = $students[$id] ?? null;
                    if ($student instanceof Student) {
                        $first = $run[0];
                        $late = $byPeriod[$first]->late_entry !== null || $date < $this->settings->today();
                        $lesson = app(PeriodOwners::class)->lesson($section, $date, $first);
                        $what = 'period '.$first.(($lesson['subject'] ?? null) !== null ? ' ('.$lesson['subject'].')' : '');
                        $title = match (true) {
                            $previous === null && $late => "{$student->name} was absent on {$when}",
                            $previous === null => "{$student->name} is marked absent today ({$when})",
                            $late => "{$student->name} missed {$what} on {$when}",
                            default => "{$student->name} missed {$what} today ({$when})",
                        };
                        $this->tellParents($tenant, $student, $title, $date, $first);
                    }
                }

                foreach ($run as $p) {
                    $notified[$p] = array_values(array_unique([...$notified[$p], $id]));
                }
            }
        }

        foreach ($notified as $p => $ids) {
            if ($ids !== $before[$p]) {
                $register = $byPeriod[$p];
                AuditRecorder::muted(fn () => $register->forceFill(['notified_absent' => $ids])->save());
            }
        }
    }

    private function tellParents(Tenant $tenant, Student $student, string $title, string $date, int $period): void
    {
        $parents = User::query()->whereIn('_id', Guardian::query()->whereIn('_id', $student->guardian_ids)->whereNotNull('user_id')->pluck('user_id')->all())->get();
        $this->notifier->notify($tenant, $parents, 'attendance.absent', $title, null, '/students/'.$student->getKey(), array_filter([
            'student_id' => (string) $student->getKey(), 'date' => $date, 'period' => $period > 0 ? $period : null,
        ], fn ($v) => $v !== null));
    }
}
