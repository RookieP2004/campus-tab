<?php

namespace App\Modules\ExamSchedule\Domain;

use App\Modules\Communication\Domain\Notifier;
use App\Modules\ExamSchedule\Models\ExamSlot;
use App\Modules\ExamSchedule\Models\InvigilationDuty;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\Cover;
use App\Modules\Timetable\Domain\ScheduleLock;
use App\Modules\Timetable\Domain\TeacherSchedule;
use App\Modules\Timetable\Domain\TimetableSettings;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Invigilation duties. The Clerk gives teachers exam rooms to watch:
 *
 *  - nobody on approved leave that day (invigilation_on_leave),
 *  - nobody already teaching (timetable in force), covering an arrangement
 *    period or invigilating at that time (invigilation_busy),
 *  - nobody past the school's most duties in one day (max_duties_per_day),
 *  - spread fairly: suggestions put the fewest duties in this exam first,
 *    and the screen shows each teacher's count.
 * The teacher is told (generic text) and sees the duty in their list.
 */
class Invigilation
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly SchoolConfigService $configs,
    ) {}

    public function maxPerDay(): int
    {
        return (int) ($this->configs->current()->body['policies']['exam_schedule']['max_duties_per_day'] ?? 2);
    }

    /** Is the teacher invigilating any paper that overlaps these times (other than this one)? */
    public function busyAt(string $staffId, string $date, string $starts, string $ends, ?string $exceptSlot = null): bool
    {
        foreach (InvigilationDuty::query()->where('teacher_id', $staffId)->where('date', $date)->where('active', true)->get() as $d) {
            if ($d->exam_slot_id !== $exceptSlot && TimetableSettings::overlaps($starts, $ends, $d->starts, $d->ends)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teachers who may take this paper's room, fewest duties in this exam first.
     *
     * @return list<array{staff_id: string, name: string, in_exam: int, that_day: int}>
     */
    public function suggestions(ExamSlot $slot): array
    {
        $counts = InvigilationDuty::query()->where('assessment_id', $slot->assessment_id)->where('active', true)->get()->countBy('teacher_id')->all();
        $day = InvigilationDuty::query()->where('date', $slot->date)->where('active', true)->get()->countBy('teacher_id')->all();
        $assigned = InvigilationDuty::query()->where('exam_slot_id', (string) $slot->getKey())->where('active', true)->pluck('teacher_id')->map(fn ($id) => (string) $id)->all();
        $onLeave = TeacherSchedule::onLeaveIds($slot->date);
        $schedule = app(TeacherSchedule::class);
        $max = $this->maxPerDay();

        $out = [];
        foreach (Staff::query()->whereIn('_id', Cover::teacherIds())->where('status', Staff::STATUS_ACTIVE)->get() as $staff) {
            $id = (string) $staff->getKey();
            if (in_array($id, $assigned, true) || in_array($id, $onLeave, true) || (int) ($day[$id] ?? 0) >= $max) {
                continue;
            }
            if ($schedule->busyAt($id, $slot->date, $slot->starts, $slot->ends, (string) $slot->getKey()) !== null) {
                continue;
            }
            $out[] = ['staff_id' => $id, 'name' => $staff->name, 'in_exam' => (int) ($counts[$id] ?? 0), 'that_day' => (int) ($day[$id] ?? 0)];
        }
        usort($out, fn ($a, $b) => [$a['in_exam'], $a['that_day'], $a['name']] <=> [$b['in_exam'], $b['that_day'], $b['name']]);

        return $out;
    }

    public function assign(User $actor, Tenant $tenant, ExamSlot $slot, string $teacherId): InvigilationDuty
    {
        $teacher = Staff::query()->where('status', Staff::STATUS_ACTIVE)->find($teacherId);
        if (! $teacher instanceof Staff || ! in_array($teacherId, Cover::teacherIds(), true)) {
            throw new ApiException('invigilator_not_found', 'Choose a teacher from the list.', 422);
        }
        if (TeacherSchedule::onLeave($teacherId, $slot->date)) {
            throw new ApiException('invigilation_on_leave', "{$teacher->name} is on leave that day and cannot invigilate.", 422);
        }

        try {
            $duty = DB::connection('mongodb')->transaction(function () use ($actor, $slot, $teacher, $teacherId): InvigilationDuty {
                // Two assignments for the same teacher at once (a duty or cover) must see each other.
                app(ScheduleLock::class)->take('teacher:'.$teacherId);
                if (InvigilationDuty::query()->where('exam_slot_id', (string) $slot->getKey())->where('teacher_id', $teacherId)->where('active', true)->exists()) {
                    throw new ApiException('invigilation_already', "{$teacher->name} already watches this room.", 409);
                }
                if (($busy = app(TeacherSchedule::class)->busyAt($teacherId, $slot->date, $slot->starts, $slot->ends, (string) $slot->getKey())) !== null) {
                    throw new ApiException('invigilation_busy', "{$teacher->name} is not free then ({$busy}).", 422, ['reason' => $busy]);
                }
                $that = InvigilationDuty::query()->where('teacher_id', $teacherId)->where('date', $slot->date)->where('active', true)->count();
                if ($that >= $this->maxPerDay()) {
                    throw new ApiException('invigilation_too_many', "{$teacher->name} already has {$that} duties that day; the school's limit is {$this->maxPerDay()}.", 422);
                }

                return InvigilationDuty::create([
                    'exam_slot_id' => (string) $slot->getKey(), 'assessment_id' => $slot->assessment_id, 'date' => $slot->date, 'starts' => $slot->starts, 'ends' => $slot->ends,
                    'room' => $slot->room, 'section_label' => $slot->section_label, 'subject_name' => $slot->subject_name,
                    'teacher_id' => $teacherId, 'teacher_name' => $teacher->name, 'active' => true, 'assigned_by' => ['id' => (string) $actor->getKey(), 'name' => $actor->name],
                ]);
            }, 5);
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'E11000')) {
                throw new ApiException('invigilation_already', "{$teacher->name} already watches this room.", 409);
            }
            throw $e;
        }

        $this->tell($tenant, $teacher);

        return $duty;
    }

    public function remove(User $actor, Tenant $tenant, InvigilationDuty $duty): InvigilationDuty
    {
        if ($duty->active) {
            $duty->fill(['active' => false, 'removed_by' => ['id' => (string) $actor->getKey(), 'name' => $actor->name]])->save();
            $teacher = Staff::query()->find($duty->teacher_id);
            if ($teacher instanceof Staff) {
                $this->tell($tenant, $teacher);
            }
        }

        return $duty;
    }

    private function tell(Tenant $tenant, Staff $teacher): void
    {
        $user = $teacher->user_id !== null ? User::query()->find($teacher->user_id) : null;
        if ($user instanceof User) {
            $this->notifier->notify($tenant, [$user], 'exams.duty', 'Your invigilation duties have changed', null, '/exams/duties');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(InvigilationDuty $d): array
    {
        return [
            'id' => (string) $d->getKey(), 'exam_slot_id' => $d->exam_slot_id, 'date' => $d->date, 'starts' => $d->starts, 'ends' => $d->ends,
            'room' => $d->room, 'section' => $d->section_label, 'subject' => $d->subject_name, 'teacher_id' => $d->teacher_id, 'teacher' => $d->teacher_name, 'active' => $d->active,
        ];
    }
}
