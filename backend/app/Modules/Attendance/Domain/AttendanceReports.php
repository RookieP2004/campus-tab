<?php

namespace App\Modules\Attendance\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Attendance\Models\AttendanceDay;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Attendance\Models\StaffAttendance;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Domain\Electives;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use Carbon\CarbonImmutable;

/**
 * Attendance reports, always limited to the sections the person may see
 * (attendance.view: school, wing, class, subject; parents their children)
 * and, for a teacher of electives only, to the students who take them
 * (decision 0021).
 *
 *   daily summary   per section: marked or not, counts, % present; staff today
 *   monthly register  students x days, printable, with each student's %
 *   below threshold students under the school's min_percent_alert, year to date
 *
 * Daily mode reads the daily register (period 0): present = P + L + half
 * of HD, over marked days that were not holidays. Period mode reads the
 * period registers through AttendanceTally: a day is periods attended /
 * periods held, the year all periods attended / all periods held, and a
 * register cell is P (all), A (none) or the day's %.
 */
class AttendanceReports
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AttendanceRegister $register,
        private readonly AttendanceSettings $settings,
        private readonly AttendanceTally $tally,
        private readonly Electives $electives,
    ) {}

    /**
     * @return list<string>|null null = every section
     */
    public function visibleSections(User $user): ?array
    {
        $scopes = $this->access->scopesFor($user, 'attendance.view');

        if (in_array('school', $scopes, true)) {
            return null;
        }

        $mine = $user->accessScope();
        $sections = [];

        if (in_array('wing', $scopes, true) && $mine['wings'] !== []) {
            $sections = array_merge($sections, Section::query()->whereIn('wing', $mine['wings'])->get()->map(fn (Section $s) => (string) $s->getKey())->all());
        }
        if (in_array('class', $scopes, true)) {
            $sections = array_merge($sections, $mine['class_sections']);
        }
        if (in_array('subject', $scopes, true)) {
            $sections = array_merge($sections, array_map(fn (string $k) => strtok($k, ':') ?: '', $mine['subject_sections']));
        }

        return array_values(array_unique(array_filter($sections)));
    }

    /**
     * The section's roll as this person may see it: the whole section, or
     * for a teacher of electives only, the students who take them.
     *
     * @return list<array{id: string, name: string, roll_no: int|null, admission_no: string}>
     */
    public function visibleRoll(User $user, Section $section): array
    {
        $roll = $this->register->roll($section);
        $only = $this->electives->only($user, 'attendance.view', (string) $section->getKey());

        return $only === null ? $roll : array_values(array_filter($roll, fn (array $s) => in_array($s['id'], $only, true)));
    }

    /**
     * @return array<string, mixed>
     */
    public function daily(User $user, string $date): array
    {
        $year = AcademicYear::current();
        $visible = $this->visibleSections($user);
        $query = Section::query()->where('year_id', (string) $year?->getKey())->orderBy('label');
        if ($visible !== null) {
            $query->whereIn('_id', $visible);
        }

        $sections = $query->get();
        $periodMode = $this->settings->periodMode();
        $held = $periodMode ? $this->settings->periodsOn($date) : null;
        $sectionIds = $sections->map(fn (Section $s) => (string) $s->getKey())->all();
        $days = AttendanceDay::query()->where('date', $date)->whereIn('section_id', $sectionIds)->get()->groupBy('section_id');
        $expected = $periodMode ? $this->register->expectedPeriods($sectionIds, $date, (int) $held) : [];
        $rows = [];
        $totals = ['students' => 0, 'present' => 0, 'absent' => 0, 'marked_sections' => 0];

        foreach ($sections as $section) {
            $sectionDays = $days[(string) $section->getKey()] ?? collect();
            // A teacher of electives counts only the students who take them (decision 0021).
            $only = $this->electives->only($user, 'attendance.view', (string) $section->getKey());
            $row = $periodMode
                ? $this->periodRow($section, $sectionDays->all(), (int) $held, $expected[(string) $section->getKey()] ?? [], $only)
                : $this->dailyRow($section, $sectionDays->sortBy('period')->first(), $only);
            $rows[] = $row['row'];

            if ($row['row']['marked']) {
                $totals['marked_sections']++;
                $totals['students'] += $row['students'];
                $totals['present'] += $row['present'];
                $totals['absent'] += $row['row']['counts']['A'];
            }
        }

        $staff = null;
        if ($this->access->allows($user, 'staff_attendance.view') || $this->access->allows($user, 'staff_attendance.manage')) {
            // The Principal's attendance is not taken, so they are not counted (StaffAttendanceService::tracked).
            $untracked = StaffAttendanceService::untrackedStaffIds();
            $records = StaffAttendance::query()->where('date', $date)->whereNotIn('staff_id', $untracked)->get();
            $active = Staff::query()->where('status', Staff::STATUS_ACTIVE)->whereNotIn('_id', $untracked)->count();
            $staff = [
                'total' => $active,
                'present' => $records->whereIn('status', ['P', 'L', 'HD'])->count(),
                'late' => $records->where('late', true)->count(),
                'not_in' => max($active - $records->whereNotNull('in')->count() - $records->where('source', 'manual')->whereNull('in')->count(), 0),
            ];
        }

        return [
            'date' => $date,
            'mode' => $periodMode ? 'period' : 'daily',
            'periods_held' => $held,
            'sections' => $rows,
            'totals' => array_merge($totals, [
                'present' => $periodMode ? round($totals['present'], 1) : $totals['present'],
                'sections' => count($rows),
                'percent' => $totals['students'] > 0 ? round($totals['present'] * 100 / $totals['students'], 1) : null,
            ]),
            'staff' => $staff,
        ];
    }

    /**
     * @param  list<string>|null  $only  the students counted (null: all)
     * @return array{row: array<string, mixed>, students: int, present: int|float}
     */
    private function dailyRow(Section $section, ?AttendanceDay $day, ?array $only = null): array
    {
        $counts = ['P' => 0, 'A' => 0, 'L' => 0, 'HD' => 0, 'LV' => 0, 'H' => 0];

        if ($day instanceof AttendanceDay) {
            foreach ($day->entries as $entry) {
                if ($only !== null && ! in_array($entry['student_id'], $only, true)) {
                    continue;
                }
                $counts[$entry['status']] = ($counts[$entry['status']] ?? 0) + 1;
            }
        }

        $total = array_sum($counts);
        $present = $counts['P'] + $counts['L'] + $counts['HD'] * 0.5;

        return [
            'row' => [
                'section_id' => (string) $section->getKey(),
                'section' => $section->label,
                'marked' => $day instanceof AttendanceDay,
                'late_entry' => $day instanceof AttendanceDay && $day->late_entry !== null,
                'counts' => $counts,
                'percent' => $total > 0 ? round($present * 100 / $total, 1) : null,
            ],
            'students' => $total,
            'present' => $present,
        ];
    }

    /**
     * Period mode: which periods are still unmarked and today's % so far.
     * counts are students: P present in every period held, A absent in
     * every one, L late in at least one, LV on leave all day, partial the rest.
     * Only the periods held count (a half day or holiday approved after
     * marking drops the rest); unmarked lists the expected periods not yet
     * marked. A date with only a daily register (marked before the school
     * switched) counts as all its periods, like AttendanceTally.
     *
     * @param  list<AttendanceDay>  $all  the section's registers that day (daily and period)
     * @param  list<int>  $expected  the periods expected to be marked
     * @param  list<string>|null  $only  the students counted (null: all)
     * @return array{row: array<string, mixed>, students: int, present: float}
     */
    private function periodRow(Section $section, array $all, int $held, array $expected, ?array $only = null): array
    {
        $registers = array_values(array_filter($all, fn (AttendanceDay $d) => $d->period > 0 && $d->period <= $held));
        $daily = $held > 0 && $registers === [] ? (array_values(array_filter($all, fn (AttendanceDay $d) => $d->period === 0))[0] ?? null) : null;
        $marked = $daily instanceof AttendanceDay ? range(1, $held) : array_values(array_unique(array_map(fn (AttendanceDay $d) => $d->period, $registers)));
        sort($marked);
        $counts = ['P' => 0, 'A' => 0, 'L' => 0, 'HD' => 0, 'LV' => 0, 'H' => 0];
        $partial = 0;
        $attended = 0.0;
        $heldTotal = 0.0;
        $students = 0;
        $present = 0.0;

        // student id => list of [status, weight in periods]
        $byStudent = [];
        foreach ($daily instanceof AttendanceDay ? [$daily] : $registers as $register) {
            foreach ($register->statusByStudent() as $studentId => $status) {
                if ($only !== null && ! in_array((string) $studentId, $only, true)) {
                    continue;
                }
                $byStudent[$studentId][] = [$status, $daily instanceof AttendanceDay ? (float) $held : 1.0];
            }
        }

        foreach ($byStudent as $marks) {
            $day = ['attended' => 0.0, 'held' => 0.0];
            foreach ($marks as [$status, $weight]) {
                if ($status === 'LV' || $status === 'H') {
                    continue;
                }
                $day['held'] += $weight;
                $day['attended'] += match ($status) {
                    'P', 'L' => $weight,
                    'HD' => $weight / 2,
                    default => 0.0,
                };
            }
            $statuses = array_column($marks, 0);
            if (in_array('L', $statuses, true)) {
                $counts['L']++;
            }
            if ($day['held'] <= 0) {
                $counts[in_array('LV', $statuses, true) ? 'LV' : 'H']++;

                continue;
            }
            $students++;
            $attended += $day['attended'];
            $heldTotal += $day['held'];
            $present += $day['attended'] / $day['held'];
            match (true) {
                $day['attended'] >= $day['held'] => $counts['P']++,
                $day['attended'] <= 0 => $counts['A']++,
                default => $partial++,
            };
        }

        return [
            'row' => [
                'section_id' => (string) $section->getKey(),
                'section' => $section->label,
                'marked' => $marked !== [],
                'late_entry' => array_filter($daily instanceof AttendanceDay ? [$daily] : $registers, fn (AttendanceDay $d) => $d->late_entry !== null) !== [],
                'counts' => $counts,
                'partial' => $partial,
                'percent' => $heldTotal > 0 ? round($attended * 100 / $heldTotal, 1) : null,
                'periods' => [
                    'held' => $held,
                    'marked' => $marked,
                    'unmarked' => array_values(array_diff($expected, $marked)),
                ],
            ],
            'students' => $students,
            'present' => $present,
        ];
    }

    /**
     * The printable monthly register for one section.
     *
     * @return array<string, mixed>
     */
    public function monthly(Section $section, string $month, ?User $viewer = null): array
    {
        // A teacher of electives sees only the students who take them (decision 0021).
        $roll = $viewer === null ? $this->register->roll($section) : $this->visibleRoll($viewer, $section);
        $start = CarbonImmutable::parse($month.'-01');
        $end = $start->endOfMonth();
        $dates = [];
        for ($d = $start; $d->lessThanOrEqualTo($end); $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $holidays = CalendarEvent::query()->where('type', 'holiday')->where('status', 'approved')
            ->where('date', '<=', $end->toDateString())->where('end_date', '>=', $start->toDateString())->get();
        $isHoliday = fn (string $date) => $holidays->first(fn ($h) => $h->date <= $date && $h->end_date >= $date) !== null;
        $lateEntries = AttendanceDay::query()->where('section_id', (string) $section->getKey())->whereNotNull('late_entry')
            ->where('date', '>=', $start->toDateString())->where('date', '<=', $end->toDateString())->pluck('date')->unique()->sort()->values()->all();

        if ($this->settings->periodMode()) {
            $tally = $this->tally->days((string) $section->getKey(), $start->toDateString(), $end->toDateString());
            $students = [];
            foreach ($roll as $student) {
                $mine = $tally[$student['id']] ?? [];
                $marks = [];
                foreach ($dates as $date) {
                    $marks[$date] = $isHoliday($date) ? 'H' : AttendanceTally::cell($mine[$date] ?? null);
                }
                $total = AttendanceTally::total($mine);
                $students[] = array_merge($student, ['marks' => $marks, 'percent' => $total['percent'], 'periods' => ['attended' => $total['attended'], 'held' => $total['held']]]);
            }

            return [
                'section' => ['id' => (string) $section->getKey(), 'label' => $section->label],
                'month' => $month,
                'mode' => 'period',
                'dates' => $dates,
                'half_days' => array_values(array_filter($dates, fn (string $d) => CalendarEvent::halfDayOn($d) !== null)),
                'late_entries' => array_values($lateEntries),
                'students' => $students,
            ];
        }

        $days = AttendanceDay::query()->where('section_id', (string) $section->getKey())->where('period', 0)
            ->where('date', '>=', $start->toDateString())->where('date', '<=', $end->toDateString())->get()->keyBy('date');

        $students = [];
        foreach ($roll as $student) {
            $marks = [];
            foreach ($dates as $date) {
                $day = $days[$date] ?? null;
                $marks[$date] = $isHoliday($date) ? 'H' : ($day instanceof AttendanceDay ? ($day->statusByStudent()[$student['id']] ?? null) : null);
            }

            $students[] = array_merge($student, ['marks' => $marks, 'percent' => self::percentOf(array_values($marks))]);
        }

        return [
            'section' => ['id' => (string) $section->getKey(), 'label' => $section->label],
            'month' => $month,
            'mode' => 'daily',
            'dates' => $dates,
            'half_days' => [],
            'late_entries' => $days->filter(fn (AttendanceDay $d) => $d->late_entry !== null)->keys()->values()->all(),
            'students' => $students,
        ];
    }

    /**
     * One student's days (for the parent, the student, and their teachers):
     * the month's marks and the % this year. The class's other students are
     * never included. In period mode each day also lists its periods.
     *
     * @return array<string, mixed>
     */
    public function student(Student $student, string $month): array
    {
        $sectionId = $student->currentEnrolment?->section_id;
        $id = (string) $student->getKey();

        if ($this->settings->periodMode()) {
            $mine = $sectionId === null ? [] : ($this->tally->days($sectionId)[$id] ?? []);
            ksort($mine);
            $late = $sectionId === null ? [] : AttendanceDay::query()->where('section_id', $sectionId)->whereNotNull('late_entry')->pluck('date')->unique()->all();
            $total = AttendanceTally::total($mine);
            $days = [];
            foreach ($mine as $date => $day) {
                if (! str_starts_with((string) $date, $month)) {
                    continue;
                }
                $cell = AttendanceTally::cell($day);
                $days[] = [
                    'date' => (string) $date,
                    'status' => is_string($cell) ? $cell : null,
                    'percent' => is_float($cell) ? $cell : null,
                    'periods' => array_map(fn (int $p, string $s) => ['period' => $p, 'status' => $s], array_keys($day['periods']), array_values($day['periods'])),
                    'late_entry' => in_array($date, $late, true),
                ];
            }

            return [
                'student' => ['id' => $id, 'name' => $student->name],
                'month' => $month,
                'mode' => 'period',
                'days' => $days,
                'percent' => $total['percent'],
                'periods' => ['attended' => $total['attended'], 'held' => $total['held']],
                'threshold' => $this->settings->all()['min_percent_alert'],
            ];
        }

        $days = $sectionId === null ? collect() : AttendanceDay::query()->where('section_id', $sectionId)->where('period', 0)->get();
        $year = $days->map(fn (AttendanceDay $d) => $d->statusByStudent()[$id] ?? null)->values()->all();
        $inMonth = $days->filter(fn (AttendanceDay $d) => str_starts_with($d->date, $month))->sortBy('date');

        return [
            'student' => ['id' => $id, 'name' => $student->name],
            'month' => $month,
            'mode' => 'daily',
            'days' => $inMonth->map(fn (AttendanceDay $d) => [
                'date' => $d->date, 'status' => $d->statusByStudent()[$id] ?? null, 'late_entry' => $d->late_entry !== null,
            ])->values()->all(),
            'percent' => self::percentOf($year),
            'periods' => null,
            'threshold' => $this->settings->all()['min_percent_alert'],
        ];
    }

    /**
     * Each student's % this year, for the sections the person may see, and
     * those below the school's threshold.
     *
     * @return array{threshold: int, students: list<array<string, mixed>>}
     */
    public function belowThreshold(User $user, ?string $sectionId = null): array
    {
        $threshold = $this->settings->all()['min_percent_alert'];
        $year = AcademicYear::current();
        $visible = $this->visibleSections($user);
        $query = Section::query()->where('year_id', (string) $year?->getKey());
        $periodMode = $this->settings->periodMode();

        if ($visible !== null) {
            $query->whereIn('_id', $visible);
        }
        if ($sectionId !== null) {
            $query->where('_id', $sectionId);
        }

        $out = [];
        foreach ($query->get() as $section) {
            $days = $periodMode ? collect() : AttendanceDay::query()->where('section_id', (string) $section->getKey())->where('period', 0)->get();
            $tally = $periodMode ? $this->tally->days((string) $section->getKey()) : [];

            foreach ($this->visibleRoll($user, $section) as $student) {
                if ($periodMode) {
                    $total = AttendanceTally::total($tally[$student['id']] ?? []);
                    [$percent, $count] = [$total['percent'], $total['working']];
                } else {
                    $marks = $days->map(fn (AttendanceDay $d) => $d->statusByStudent()[$student['id']] ?? null)->all();
                    [$percent, $count] = [self::percentOf(array_values($marks)), count(array_filter($marks))];
                }

                if ($percent !== null && $percent < $threshold) {
                    $out[] = array_merge($student, ['section' => $section->label, 'section_id' => (string) $section->getKey(), 'percent' => $percent, 'days' => $count]);
                }
            }
        }

        usort($out, fn ($a, $b) => $a['percent'] <=> $b['percent']);

        return ['threshold' => $threshold, 'students' => $out];
    }

    /**
     * Daily mode: the % over marked days that were not holidays.
     *
     * @param  list<string|null>  $marks
     */
    public static function percentOf(array $marks): ?float
    {
        $counted = array_filter($marks, fn ($m) => $m !== null && $m !== 'H');

        if ($counted === []) {
            return null;
        }

        $present = 0.0;
        foreach ($counted as $mark) {
            $present += match ($mark) {
                'P', 'L' => 1.0,
                'HD' => 0.5,
                default => 0.0,
            };
        }

        return round($present * 100 / count($counted), 1);
    }
}
