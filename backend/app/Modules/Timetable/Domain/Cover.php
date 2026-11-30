<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Attendance\Domain\AttendanceSettings;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Models\Arrangement;
use App\Support\Http\ApiException;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Exception\BulkWriteException;

/**
 * Substitution. When a teacher's leave is approved, each timetabled period
 * of theirs on a working day needs cover (the needs-cover list from Phase
 * 5, now by period). For each period the list suggests substitutes:
 *
 *  1. only teachers free in that period: not teaching, not covering, not
 *     invigilating at that time, and not on leave that day;
 *  2. those who teach the same subject first;
 *  3. then the fewest arrangement periods this month;
 *  4. then by name.
 *
 * The Clerk, the Principal or the wing's Vice Principal (timetable.arrange)
 * assigns one. The substitute is told (a generic notification), the period
 * shows in their timetable, and it counts in the arrangement report.
 */
class Cover
{
    public function __construct(
        private readonly Timetables $timetables,
        private readonly TimetableSettings $settings,
        private readonly TeacherSchedule $schedule,
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
    ) {}

    /**
     * The periods an approved staff leave leaves without a teacher.
     *
     * @return list<array{date: string, day: int, period: int, starts: string, ends: string, section_id: string, section: string, wing: string|null, subject_id: string, subject: string}>
     */
    public function periodsFor(LeaveRequest $leave): array
    {
        $staffId = (string) ($leave->applicant['staff_id'] ?? '');
        $dates = (array) ($leave->approved['working'] ?? []);

        return $this->periodsForStaff($staffId, $dates, TeacherSchedule::halfOf($leave));
    }

    /**
     * @param  list<string>  $dates
     * @param  string|null  $half  first | second for a half-day leave: only the periods in that half
     * @return list<array{date: string, day: int, period: int, starts: string, ends: string, section_id: string, section: string, wing: string|null, subject_id: string, subject: string}>
     */
    public function periodsForStaff(string $staffId, array $dates, ?string $half = null): array
    {
        $rows = [];
        if ($staffId === '') {
            return $rows;
        }

        foreach ($dates as $date) {
            if (CalendarEvent::holidayOn($date) !== null) {
                continue;
            }
            // A half day holds only its first periods; the rest need no cover.
            $held = CalendarEvent::halfDayOn($date) !== null ? app(AttendanceSettings::class)->periodsOn($date) : PHP_INT_MAX;
            $day = CarbonImmutable::parse($date)->isoWeekday();
            foreach ($this->timetables->inForceForTeacher($staffId, $date) as $timetable) {
                foreach ($timetable->slots as $slot) {
                    if (($slot['teacher_id'] ?? null) !== $staffId || (int) $slot['day'] !== $day) {
                        continue;
                    }
                    $bell = $this->settings->bell($timetable->wing, (int) $slot['period']);
                    // A half-day leave needs cover only in the half the teacher is away.
                    if ($bell === null || (int) $slot['period'] > $held || ! TeacherSchedule::inHalf($half, (int) $slot['period'])) {
                        continue;
                    }
                    $rows[] = [
                        'date' => $date, 'day' => $day, 'period' => (int) $slot['period'], 'starts' => $bell['starts'], 'ends' => $bell['ends'],
                        'section_id' => $timetable->section_id, 'section' => $timetable->section_label, 'wing' => $timetable->wing,
                        'subject_id' => $slot['subject_id'], 'subject' => $slot['subject_name'],
                    ];
                }
            }
        }

        usort($rows, fn ($a, $b) => [$a['date'], $a['starts'], $a['section']] <=> [$b['date'], $b['starts'], $b['section']]);

        return $rows;
    }

    /**
     * The needs-cover list for a date range (or one leave), with what is
     * already arranged, limited to the sections this person may arrange.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $user, string $from, string $to, ?string $leaveId = null): array
    {
        $query = LeaveRequest::query()->where('kind', 'staff')->where('status', LeaveRequest::APPROVED)->where('approved.from', '<=', $to)->where('approved.to', '>=', $from);
        if ($leaveId !== null) {
            $query->where('_id', $leaveId);
        }

        $out = [];
        foreach ($query->get() as $leave) {
            $periods = array_filter($this->periodsFor($leave), fn (array $p) => $p['date'] >= $from && $p['date'] <= $to && $this->mayArrange($user, $p));
            if ($periods === []) {
                continue;
            }
            $arranged = Arrangement::query()->where('leave_request_id', (string) $leave->getKey())->where('active', true)->get()
                ->keyBy(fn (Arrangement $a) => $a->section_id.'|'.$a->date.'|'.$a->period);

            foreach ($periods as $p) {
                $a = $arranged[$p['section_id'].'|'.$p['date'].'|'.$p['period']] ?? null;
                $out[] = array_merge($p, [
                    'leave_request_id' => (string) $leave->getKey(),
                    'teacher' => $leave->applicant['name'],
                    'arrangement' => $a instanceof Arrangement ? ['id' => (string) $a->getKey(), 'substitute_id' => $a->substitute_id, 'substitute' => $a->substitute_name] : null,
                ]);
            }
        }

        usort($out, fn ($a, $b) => [$a['date'], $a['starts'], $a['section']] <=> [$b['date'], $b['starts'], $b['section']]);

        return $out;
    }

    /**
     * Ranked substitutes for one period.
     *
     * @param  array{date: string, period: int, starts: string, ends: string, subject_id: string}  $period
     * @return list<array{staff_id: string, name: string, same_subject: bool, this_month: int, periods_that_day: int, over_daily_load: bool}>
     */
    public function suggestions(array $period, string $absentStaffId): array
    {
        $year = AcademicYear::current();
        $month = substr($period['date'], 0, 7);
        $onLeave = TeacherSchedule::onLeaveIds($period['date']);
        $limit = $this->settings->all()['max_periods_per_day'];

        $sameSubject = $year instanceof AcademicYear
            ? TeachingAssignment::query()->where('year_id', (string) $year->getKey())->where('subject_id', $period['subject_id'])->pluck('teacher_id')->map(fn ($id) => (string) $id)->unique()->all()
            : [];
        $counts = Arrangement::query()->where('month', $month)->where('active', true)->get()->countBy('substitute_id')->all();

        $teachers = self::teacherIds();
        $out = [];
        foreach (Staff::query()->whereIn('_id', $teachers)->where('status', Staff::STATUS_ACTIVE)->whereNotNull('user_id')->get() as $staff) {
            $id = (string) $staff->getKey();
            if ($id === $absentStaffId || in_array($id, $onLeave, true)) {
                continue;
            }
            if ($this->schedule->busyAt($id, $period['date'], $period['starts'], $period['ends']) !== null) {
                continue;
            }
            $that = $this->schedule->countOn($id, $period['date']);
            $out[] = [
                'staff_id' => $id, 'name' => $staff->name, 'same_subject' => in_array($id, $sameSubject, true),
                'this_month' => (int) ($counts[$id] ?? 0), 'periods_that_day' => $that, 'over_daily_load' => $that + 1 > $limit,
            ];
        }

        usort($out, fn ($a, $b) => [$a['same_subject'] ? 0 : 1, $a['this_month'], $a['name']] <=> [$b['same_subject'] ? 0 : 1, $b['this_month'], $b['name']]);

        return $out;
    }

    /**
     * Find one needs-cover period of a leave.
     *
     * @return array{leave: LeaveRequest, period: array<string, mixed>}
     */
    public function findPeriod(string $leaveId, string $date, int $period, string $sectionId): array
    {
        $leave = LeaveRequest::query()->where('kind', 'staff')->find($leaveId);
        if (! $leave instanceof LeaveRequest || $leave->status !== LeaveRequest::APPROVED) {
            throw new ApiException('leave_not_approved', 'Cover can be arranged only for approved leave.', 422);
        }

        foreach ($this->periodsFor($leave) as $p) {
            if ($p['date'] === $date && $p['period'] === $period && $p['section_id'] === $sectionId) {
                return ['leave' => $leave, 'period' => $p];
            }
        }

        throw new ApiException('cover_period_not_found', 'That period does not need cover for this leave.', 422);
    }

    public function assign(User $actor, Tenant $tenant, string $leaveId, string $date, int $period, string $sectionId, string $substituteId): Arrangement
    {
        ['leave' => $leave, 'period' => $p] = $this->findPeriod($leaveId, $date, $period, $sectionId);
        if (! $this->mayArrange($actor, $p)) {
            throw new ApiException('permission_denied', 'You can arrange cover only for the sections of your wing.', 403);
        }
        if ($date < $this->settings->today()) {
            throw new ApiException('cover_date_past', 'That day is over; cover can be arranged for today or later.', 422);
        }

        $substitute = Staff::query()->where('status', Staff::STATUS_ACTIVE)->find($substituteId);
        if (! $substitute instanceof Staff || ! in_array($substituteId, self::teacherIds(), true)) {
            throw new ApiException('substitute_not_found', 'Choose a teacher from the list.', 422);
        }
        $absentId = (string) $leave->applicant['staff_id'];
        if ($substituteId === $absentId || TeacherSchedule::onLeave($substituteId, $date)) {
            throw new ApiException('substitute_on_leave', "{$substitute->name} is on leave that day and cannot take the period.", 422);
        }

        $arrangement = DB::connection('mongodb')->transaction(function () use ($actor, $leave, $p, $substitute, $substituteId, $absentId): Arrangement {
            // Two assignments for the same teacher at once (cover or a duty) must see each other.
            app(ScheduleLock::class)->take('teacher:'.$substituteId);
            $existing = Arrangement::query()->where('section_id', $p['section_id'])->where('date', $p['date'])->where('period', $p['period'])->where('active', true)->first();
            if ($existing instanceof Arrangement) {
                if ($existing->substitute_id === $substituteId) {
                    return $existing;
                }
                throw new ApiException('cover_already_arranged', "{$existing->substitute_name} already takes this period. Remove that arrangement first.", 409);
            }
            if (($busy = $this->schedule->busyAt($substituteId, $p['date'], $p['starts'], $p['ends'])) !== null) {
                throw new ApiException('substitute_busy', "{$substitute->name} is not free in that period ({$busy}).", 422, ['reason' => $busy]);
            }

            try {
                return Arrangement::create([
                    'date' => $p['date'], 'month' => substr($p['date'], 0, 7), 'day' => $p['day'], 'period' => $p['period'], 'starts' => $p['starts'], 'ends' => $p['ends'],
                    'section_id' => $p['section_id'], 'section_label' => $p['section'], 'wing' => $p['wing'], 'subject_id' => $p['subject_id'], 'subject_name' => $p['subject'],
                    'absent_teacher_id' => $absentId, 'absent_teacher_name' => $leave->applicant['name'], 'leave_request_id' => (string) $leave->getKey(),
                    'substitute_id' => $substituteId, 'substitute_name' => $substitute->name, 'active' => true, 'assigned_by' => Timetables::who($actor),
                ]);
            } catch (BulkWriteException|QueryException) {
                throw new ApiException('cover_already_arranged', 'Someone arranged this period a moment ago. Reload the list.', 409);
            }
        }, 5);

        if ($arrangement->wasRecentlyCreated) {
            $user = $substitute->user_id !== null ? User::query()->find($substitute->user_id) : null;
            if ($user instanceof User) {
                // In the app and outside it alike, the notice names no one and nothing.
                $this->notifier->notify($tenant, [$user], 'timetable.arrangement', 'You have a new arrangement period', null, '/timetable/me?date='.$arrangement->date);
            }
        }

        return $arrangement;
    }

    public function remove(User $actor, Tenant $tenant, Arrangement $arrangement, string $reason): Arrangement
    {
        if (! $arrangement->active) {
            return $arrangement;
        }
        if (! $this->mayArrange($actor, ['wing' => $arrangement->wing, 'section_id' => $arrangement->section_id])) {
            throw new ApiException('permission_denied', 'You can arrange cover only for the sections of your wing.', 403);
        }

        $arrangement->fill(['active' => false, 'removed' => Timetables::who($actor) + ['reason' => $reason]])->save();
        $this->tellRemoved($tenant, [$arrangement]);

        return $arrangement;
    }

    /**
     * Cancelling approved leave frees the substitutes for the days not yet
     * taken. It runs inside the cancellation's transaction, so it tells
     * nobody: the caller passes the rows to tellReleased() once the
     * transaction has committed.
     *
     * @param  list<string>  $dates
     * @return list<Arrangement> the arrangements it switched off
     */
    public function releaseForLeave(string $leaveId, array $dates): array
    {
        $rows = Arrangement::query()->where('leave_request_id', $leaveId)->where('active', true)->whereIn('date', $dates)->get();
        foreach ($rows as $a) {
            $a->fill(['active' => false, 'removed' => ['id' => 'system', 'name' => 'Leave cancelled', 'reason' => 'leave_cancelled']])->save();
        }

        return $rows->all();
    }

    /**
     * @param  list<Arrangement>  $rows  from releaseForLeave, after the commit
     */
    public function tellReleased(array $rows): void
    {
        $tenant = Tenant::query()->find(app(TenantContext::class)->require());
        if ($tenant instanceof Tenant) {
            $this->tellRemoved($tenant, $rows);
        }
    }

    /**
     * @param  list<Arrangement>  $rows
     */
    private function tellRemoved(Tenant $tenant, array $rows): void
    {
        $staffIds = array_values(array_unique(array_map(fn (Arrangement $a) => $a->substitute_id, $rows)));
        if ($staffIds === []) {
            return;
        }
        $users = User::query()->whereIn('_id', Staff::query()->whereIn('_id', $staffIds)->whereNotNull('user_id')->pluck('user_id')->all())->get();
        $this->notifier->notify($tenant, $users, 'timetable.arrangement_removed', 'An arrangement period of yours was called off', null, '/timetable/me');
    }

    /**
     * The teachers this year: anyone with a teaching assignment or a class
     * of their own. Office staff are never offered as substitutes.
     *
     * @return list<string> staff ids
     */
    public static function teacherIds(): array
    {
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear) {
            return [];
        }
        $yearId = (string) $year->getKey();

        return array_values(array_unique(array_map('strval', [
            ...TeachingAssignment::query()->where('year_id', $yearId)->pluck('teacher_id')->all(),
            ...Section::query()->where('year_id', $yearId)->whereNotNull('class_teacher_id')->pluck('class_teacher_id')->all(),
        ])));
    }

    /**
     * School scope arranges anywhere; wing scope only for its own wing.
     *
     * @param  array{wing?: string|null, section_id?: string}  $period
     */
    public function mayArrange(User $user, array $period): bool
    {
        $subject = new SectionSubject((string) ($period['section_id'] ?? ''), $period['wing'] ?? null);

        return $this->access->allows($user, 'timetable.arrange', $subject);
    }
}
