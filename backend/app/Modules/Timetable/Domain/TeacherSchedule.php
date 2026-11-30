<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\Attendance\Domain\AttendanceSettings;
use App\Modules\ExamSchedule\Domain\Invigilation;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Licensing\Domain\Modules;
use App\Modules\Timetable\Models\Arrangement;
use App\Modules\Timetable\Models\Timetable;
use Carbon\CarbonImmutable;

/**
 * What one teacher has on a date: their lessons from the timetables in
 * force, the arrangement periods they took as a substitute, and (when the
 * exam schedule module is on) their invigilation duties. Used by the
 * teacher's own timetable, the substitute suggestions and the invigilation
 * checks ("nobody already teaching at that time").
 */
class TeacherSchedule
{
    public function __construct(
        private readonly Timetables $timetables,
        private readonly TimetableSettings $settings,
        private readonly Modules $modules,
    ) {}

    /**
     * @return list<array{kind: string, period: int, starts: string, ends: string, section_id: string, section: string, subject: string, room: string|null, arrangement_id?: string, absent_teacher?: string}>
     */
    public function on(string $staffId, string $date): array
    {
        // With the timetable module off, nothing from it counts (lessons or arrangement periods).
        if (! $this->modules->enabled('timetable')) {
            return [];
        }

        $day = CarbonImmutable::parse($date)->isoWeekday();
        $rows = [];

        foreach ($this->timetables->inForceForTeacher($staffId, $date) as $timetable) {
            foreach ($timetable->slots as $slot) {
                if (($slot['teacher_id'] ?? null) !== $staffId || (int) $slot['day'] !== $day) {
                    continue;
                }
                $bell = $this->settings->bell($timetable->wing, (int) $slot['period']);
                if ($bell === null) {
                    continue;
                }
                $rows[] = [
                    'kind' => 'lesson', 'period' => (int) $slot['period'], 'starts' => $bell['starts'], 'ends' => $bell['ends'],
                    'section_id' => $timetable->section_id, 'section' => $timetable->section_label, 'subject' => $slot['subject_name'], 'room' => $slot['room'] ?? null,
                ];
            }
        }

        foreach (Arrangement::query()->where('substitute_id', $staffId)->where('date', $date)->where('active', true)->get() as $a) {
            $rows[] = [
                'kind' => 'arrangement', 'period' => $a->period, 'starts' => $a->starts, 'ends' => $a->ends, 'section_id' => $a->section_id,
                'section' => $a->section_label, 'subject' => $a->subject_name, 'room' => null, 'arrangement_id' => (string) $a->getKey(), 'absent_teacher' => $a->absent_teacher_name,
            ];
        }

        usort($rows, fn ($a, $b) => [$a['starts'], $a['section']] <=> [$b['starts'], $b['section']]);

        return $rows;
    }

    /** Is the teacher teaching, covering or (with exams on) invigilating at any moment between these times? */
    public function busyAt(string $staffId, string $date, string $starts, string $ends, ?string $exceptInvigilationSlot = null): ?string
    {
        foreach ($this->on($staffId, $date) as $row) {
            if (TimetableSettings::overlaps($starts, $ends, $row['starts'], $row['ends'])) {
                return $row['kind'] === 'lesson' ? 'teaching' : 'arrangement';
            }
        }

        if ($this->modules->enabled('exam_schedule')
            && app(Invigilation::class)->busyAt($staffId, $date, $starts, $ends, $exceptInvigilationSlot)) {
            return 'invigilating';
        }

        return null;
    }

    /** On approved leave that day? (Nobody on leave can be given a period or a duty.) */
    public static function onLeave(string $staffId, string $date): bool
    {
        return LeaveRequest::query()->where('kind', 'staff')->where('status', LeaveRequest::APPROVED)->where('applicant_staff_id', $staffId)
            ->where('approved.from', '<=', $date)->where('approved.to', '>=', $date)->exists();
    }

    /**
     * Away for this period? Whole-day leave covers every period. A half
     * day's leave (half_day first | second, approved for the dates asked)
     * covers half the day: the first half is the periods held on a school
     * half day (policies.attendance.half_day_periods, 4 by default), the
     * second half the periods after them.
     */
    public static function onLeaveInPeriod(string $staffId, string $date, int $period): bool
    {
        $leaves = LeaveRequest::query()->where('kind', 'staff')->where('status', LeaveRequest::APPROVED)->where('applicant_staff_id', $staffId)
            ->where('approved.from', '<=', $date)->where('approved.to', '>=', $date)->get();

        foreach ($leaves as $leave) {
            // The approval keeps the half only when it kept the dates asked for.
            $half = self::halfOf($leave);
            if ($half === null) {
                return true;
            }
            if (self::inHalf($half, $period)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a period falls in the half of the day a half-day leave takes
     * (first: periods 1 to half_day_periods; second: the periods after).
     * No half (a whole-day leave) takes every period.
     */
    public static function inHalf(?string $half, int $period): bool
    {
        if ($half === null) {
            return true;
        }

        return ($half === 'first') === ($period <= (int) app(AttendanceSettings::class)->all()['half_day_periods']);
    }

    /**
     * The half a leave takes, or null for whole days. The approval keeps the
     * half only when it kept the dates asked for.
     */
    public static function halfOf(LeaveRequest $leave): ?string
    {
        $approved = (array) ($leave->approved ?? []);

        return ($approved['from'] ?? $leave->from) === $leave->from && ($approved['to'] ?? $leave->to) === $leave->to ? $leave->half_day : null;
    }

    /**
     * Staff ids on approved leave that day.
     *
     * @return list<string>
     */
    public static function onLeaveIds(string $date): array
    {
        return LeaveRequest::query()->where('kind', 'staff')->where('status', LeaveRequest::APPROVED)
            ->where('approved.from', '<=', $date)->where('approved.to', '>=', $date)->pluck('applicant_staff_id')->filter()->map(fn ($id) => (string) $id)->values()->all();
    }

    /** How many periods the teacher has on the date (lessons plus arrangements). */
    public function countOn(string $staffId, string $date): int
    {
        return count($this->on($staffId, $date));
    }

    /**
     * The section's lesson in a period on a date, from the timetable in force.
     *
     * @return array{timetable: Timetable, slot: array<string, mixed>, starts: string, ends: string}|null
     */
    public function lessonAt(string $sectionId, string $date, int $period): ?array
    {
        $timetable = $this->timetables->inForce($sectionId, $date);
        if (! $timetable instanceof Timetable) {
            return null;
        }
        $day = CarbonImmutable::parse($date)->isoWeekday();
        foreach ($timetable->slots as $slot) {
            if ((int) $slot['day'] === $day && (int) $slot['period'] === $period) {
                $bell = $this->settings->bell($timetable->wing, $period);

                return $bell === null ? null : ['timetable' => $timetable, 'slot' => $slot, 'starts' => $bell['starts'], 'ends' => $bell['ends']];
            }
        }

        return null;
    }
}
