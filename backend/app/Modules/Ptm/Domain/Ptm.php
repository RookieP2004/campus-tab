<?php

namespace App\Modules\Ptm\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\Attendance\Domain\AttendanceSettings;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Ptm\Models\PtmBooking;
use App\Modules\Ptm\Models\PtmMeeting;
use App\Modules\Ptm\Models\PtmSlot;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Parent-teacher meetings.
 *
 *  - The Principal or the Clerk creates a meeting (date, hours, classes);
 *    the teachers of those classes are told to publish their slots.
 *  - A teacher publishes their own slots inside the meeting's hours; the
 *    parents of the children they teach there are told once.
 *  - A parent books one slot per teacher per meeting for each child, with
 *    a teacher who teaches that child. Two bookings can never take the
 *    same slot: the booking runs in a transaction and two unique indexes
 *    over the live bookings refuse a second one even when two parents
 *    press at the same moment.
 *  - A parent may move or cancel a booking until change_cutoff_hours
 *    before the slot; after that it stays.
 *  - Reminders go remind_before_hours before; the teacher marks who came;
 *    the Principal sees a summary.
 * Every notification is generic: no names, classes or times.
 */
class Ptm
{
    public function __construct(
        private readonly PtmPeople $people,
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
        private readonly SchoolConfigService $configs,
        private readonly AttendanceSettings $clock,
    ) {}

    /**
     * @return array{change_cutoff_hours: int, remind_before_hours: int}
     */
    public function settings(): array
    {
        $p = (array) ($this->configs->current()->body['policies']['ptm'] ?? []);

        return ['change_cutoff_hours' => (int) ($p['change_cutoff_hours'] ?? 24), 'remind_before_hours' => (int) ($p['remind_before_hours'] ?? 24)];
    }

    /**
     * @param  array{title: string, date: string, starts: string, ends: string, class_ids: list<string>}  $input
     */
    public function createMeeting(User $actor, Tenant $tenant, array $input): PtmMeeting
    {
        if ($input['date'] < $this->clock->today()) {
            throw new ApiException('ptm_date_past', 'Choose today or a later date.', 422);
        }
        if ($input['ends'] <= $input['starts']) {
            throw new ApiException('ptm_hours_invalid', 'The meeting must end after it starts.', 422);
        }
        $year = AcademicYear::current();
        $classes = SchoolClass::query()->where('year_id', $year instanceof AcademicYear ? (string) $year->getKey() : '')->whereIn('_id', $input['class_ids'])->orderBy('order')->get();
        if ($classes->count() !== count(array_unique($input['class_ids'])) || $classes->isEmpty()) {
            throw new ApiException('ptm_classes_invalid', 'Choose the classes from this year.', 422);
        }

        $meeting = PtmMeeting::create([
            'title' => trim($input['title']), 'date' => $input['date'], 'starts' => $input['starts'], 'ends' => $input['ends'],
            'class_ids' => $classes->map(fn ($c) => (string) $c->getKey())->values()->all(), 'class_names' => $classes->pluck('name')->values()->all(),
            'created_by' => ['id' => (string) $actor->getKey(), 'name' => $actor->name],
        ]);

        $teacherIds = [];
        foreach ($this->people->sections($meeting) as $section) {
            $teacherIds = [...$teacherIds, ...$this->people->sectionTeachers((string) $section->getKey())];
        }
        $users = User::query()->whereIn('_id', Staff::query()->whereIn('_id', array_values(array_unique($teacherIds)))->whereNotNull('user_id')->pluck('user_id')->all())->get();
        $this->notifier->notify($tenant, $users, 'ptm.open', 'A parent-teacher meeting needs your time slots', null, '/ptm/'.$meeting->getKey());

        return $meeting;
    }

    public function deleteMeeting(PtmMeeting $meeting): void
    {
        if (PtmBooking::query()->where('meeting_id', (string) $meeting->getKey())->where('active', true)->exists()) {
            throw new ApiException('ptm_has_bookings', 'Parents have booked slots at this meeting. It cannot be deleted.', 409);
        }
        $meeting->delete();
    }

    /**
     * @return list<PtmSlot>
     */
    public function publishSlots(User $teacher, Tenant $tenant, PtmMeeting $meeting, string $starts, string $ends, int $minutes): array
    {
        $staff = $this->people->staffOf($teacher);
        $sections = $staff instanceof Staff ? $this->people->teacherSections($meeting, (string) $staff->getKey()) : [];
        if (! $staff instanceof Staff || $sections === []) {
            throw new ApiException('ptm_not_your_meeting', 'You do not teach any class this meeting is for.', 403);
        }
        if ($meeting->date < $this->clock->today()) {
            throw new ApiException('ptm_date_past', 'This meeting is over.', 422);
        }
        if ($starts < $meeting->starts || $ends > $meeting->ends || $ends <= $starts) {
            throw new ApiException('ptm_slots_outside', "Slots must fall between {$meeting->starts} and {$meeting->ends}.", 422);
        }
        if ($minutes < 5 || $minutes > 60) {
            throw new ApiException('ptm_slot_length', 'A slot is 5 to 60 minutes long.', 422);
        }

        $made = [];
        $cursor = CarbonImmutable::parse($meeting->date.' '.$starts, 'Asia/Kolkata');
        $end = CarbonImmutable::parse($meeting->date.' '.$ends, 'Asia/Kolkata');
        while ($cursor->addMinutes($minutes) <= $end) {
            $s = $cursor->format('H:i');
            $e = $cursor->addMinutes($minutes)->format('H:i');
            $made[] = ['s' => $s, 'e' => $e, 'at' => $cursor->utc()];
            $cursor = $cursor->addMinutes($minutes);
        }
        if ($made === []) {
            throw new ApiException('ptm_slot_length', 'The time is shorter than one slot.', 422);
        }

        $meetingId = (string) $meeting->getKey();
        $slots = DB::connection('mongodb')->transaction(function () use ($meetingId, $staff, $meeting, $made): array {
            // Every publish writes the meeting first, so two at once conflict and
            // one runs again: the overlap check below then sees the other's slots.
            $this->lockMeeting($meetingId);
            $mine = PtmSlot::query()->where('meeting_id', $meetingId)->where('teacher_id', (string) $staff->getKey())->get();
            foreach ($made as $m) {
                if ($mine->contains(fn (PtmSlot $x) => $x->starts < $m['e'] && $m['s'] < $x->ends)) {
                    throw new ApiException('ptm_slots_overlap', 'These slots overlap slots you already published.', 422);
                }
            }

            return array_map(fn (array $m) => PtmSlot::create([
                'meeting_id' => $meetingId, 'teacher_id' => (string) $staff->getKey(), 'teacher_name' => $staff->name, 'teacher_user_id' => $staff->user_id,
                'date' => $meeting->date, 'starts' => $m['s'], 'ends' => $m['e'], 'starts_at' => $m['at'],
            ]), $made);
        }, 5);

        // The parents of the children this teacher meets are told once that
        // slots are open. Each parent is added to told_parent_ids by a single
        // conditional update, so two teachers publishing at once never tell
        // the same parent twice.
        $new = [];
        // Of an elective, only the parents of children who take it (decision 0021).
        foreach ($this->people->parentsOfStudents($this->people->studentsOf((string) $staff->getKey(), $sections)) as $parentId) {
            if (PtmMeeting::query()->where('_id', $meetingId)->where('told_parent_ids', '!=', $parentId)->toBase()->push('told_parent_ids', $parentId) > 0) {
                $new[] = $parentId;
            }
        }
        if ($new !== []) {
            $this->notifier->notify($tenant, User::query()->whereIn('_id', $new)->get(), 'ptm.open', 'Parent-teacher meeting slots are open for booking', null, '/ptm/'.$meetingId);
        }

        return $slots;
    }

    public function removeSlot(User $teacher, PtmSlot $slot): void
    {
        $staff = $this->people->staffOf($teacher);
        if (! $staff instanceof Staff || (string) $staff->getKey() !== $slot->teacher_id) {
            throw new ApiException('not_found', 'The record was not found.', 404);
        }
        // Same lock as booking (the meeting), so a removal and a booking at once
        // never leave a live booking on a removed slot.
        DB::connection('mongodb')->transaction(function () use ($slot): void {
            $this->lockMeeting($slot->meeting_id);
            if (PtmBooking::query()->where('slot_id', (string) $slot->getKey())->where('active', true)->exists()) {
                throw new ApiException('ptm_slot_booked', 'A parent has booked this slot. It cannot be removed.', 409);
            }
            PtmSlot::query()->findOrFail((string) $slot->getKey())->delete();
        }, 5);
    }

    /** Write the meeting document so concurrent slot changes and bookings conflict and run one after the other. */
    private function lockMeeting(string $meetingId): void
    {
        PtmMeeting::query()->where('_id', $meetingId)->increment('slot_writes');
    }

    /** The slot as it is now, inside the transaction: it may have been removed meanwhile. */
    private function liveSlot(PtmSlot $slot): PtmSlot
    {
        $fresh = PtmSlot::query()->find((string) $slot->getKey());
        if (! $fresh instanceof PtmSlot) {
            throw new ApiException('ptm_slot_gone', 'The teacher has just removed this slot. Choose another.', 409);
        }

        return $fresh;
    }

    public function book(User $parent, Tenant $tenant, PtmSlot $slot, string $studentId): PtmBooking
    {
        $meeting = PtmMeeting::query()->findOrFail($slot->meeting_id);
        $student = $this->assertMayBookFor($parent, $meeting, $slot, $studentId);
        $this->assertFuture($slot);

        $booking = $this->guarded(fn () => DB::connection('mongodb')->transaction(function () use ($parent, $slot, $student, $meeting): PtmBooking {
            $this->lockMeeting($slot->meeting_id);
            $slot = $this->liveSlot($slot);
            $this->assertFree($slot, $meeting, (string) $student->getKey(), null);

            return $this->makeBooking($parent, $slot, $student);
        }, 5));

        $this->tellTeacher($tenant, $slot);

        return $booking;
    }

    public function move(User $parent, Tenant $tenant, PtmBooking $booking, PtmSlot $slot): PtmBooking
    {
        $this->assertOwnsBooking($parent, $booking);
        $this->assertBeforeCutoff($booking);
        if ($slot->meeting_id !== $booking->meeting_id || $slot->teacher_id !== $booking->teacher_id) {
            throw new ApiException('ptm_move_same_teacher', 'Move to another slot of the same teacher at this meeting.', 422);
        }
        $this->assertFuture($slot);
        $student = Student::query()->findOrFail($booking->student_id);
        $meeting = PtmMeeting::query()->findOrFail($slot->meeting_id);

        $moved = $this->guarded(fn () => DB::connection('mongodb')->transaction(function () use ($parent, $booking, $slot, $student, $meeting): PtmBooking {
            $old = PtmBooking::query()->findOrFail((string) $booking->getKey());
            if (! $old->active) {
                throw new ApiException('ptm_booking_ended', 'This booking was already changed.', 409);
            }
            $old->fill(['active' => false, 'ended' => 'moved'])->save();
            $this->lockMeeting($slot->meeting_id);
            $slot = $this->liveSlot($slot);
            $this->assertFree($slot, $meeting, (string) $student->getKey(), (string) $old->getKey());

            return $this->makeBooking($parent, $slot, $student);
        }, 5));

        $this->tellTeacher($tenant, $slot);

        return $moved;
    }

    public function cancel(User $parent, Tenant $tenant, PtmBooking $booking): PtmBooking
    {
        $this->assertOwnsBooking($parent, $booking);
        $this->assertBeforeCutoff($booking);
        if (! $booking->active) {
            return $booking;
        }
        $booking->fill(['active' => false, 'ended' => 'cancelled'])->save();
        $this->tellTeacher($tenant, PtmSlot::query()->findOrFail($booking->slot_id));

        return $booking;
    }

    public function markAttendance(User $teacher, PtmBooking $booking, bool $attended): PtmBooking
    {
        $staff = $this->people->staffOf($teacher);
        if (! $staff instanceof Staff || (string) $staff->getKey() !== $booking->teacher_id || ! $booking->active) {
            throw new ApiException('not_found', 'The record was not found.', 404);
        }
        $day = PtmSlot::query()->find($booking->slot_id)?->date;
        if ($day === null || $day > $this->clock->today()) {
            throw new ApiException('ptm_not_yet', 'Mark attendance on the day of the meeting.', 422);
        }
        $booking->fill(['attendance' => $attended ? 'attended' : 'absent'])->save();

        return $booking;
    }

    /**
     * Reminders for bookings starting within remind_before_hours: the
     * parent once per booking, each teacher once per meeting.
     *
     * @return array{parents: int, teachers: int}
     */
    public function sendReminders(Tenant $tenant): array
    {
        $now = $this->clock->now()->utc();
        $until = $now->addHours($this->settings()['remind_before_hours']);
        $due = PtmBooking::query()->where('active', true)->where('reminded', false)->where('starts_at', '>', $now)->where('starts_at', '<=', $until)->get();
        $parents = 0;
        $teachers = 0;

        foreach ($due as $b) {
            $user = User::query()->find($b->booked_by_id);
            if ($user instanceof User) {
                $parents += $this->notifier->notify($tenant, [$user], 'ptm.reminder', 'Reminder: you have a parent-teacher meeting soon', null, '/ptm/'.$b->meeting_id);
            }
            $b->forceFill(['reminded' => true])->save();
        }

        foreach ($due->groupBy('meeting_id') as $meetingId => $rows) {
            $meeting = PtmMeeting::query()->find($meetingId);
            if (! $meeting instanceof PtmMeeting) {
                continue;
            }
            $staffIds = array_values(array_diff($rows->pluck('teacher_id')->unique()->all(), $meeting->reminded_teacher_ids));
            $users = User::query()->whereIn('_id', Staff::query()->whereIn('_id', $staffIds)->whereNotNull('user_id')->pluck('user_id')->all())->get();
            $teachers += $this->notifier->notify($tenant, $users, 'ptm.reminder', 'Reminder: you have a parent-teacher meeting soon', null, '/ptm/'.$meetingId);
            $meeting->forceFill(['reminded_teacher_ids' => [...$meeting->reminded_teacher_ids, ...$staffIds]])->save();
        }

        return ['parents' => $parents, 'teachers' => $teachers];
    }

    /**
     * For the Principal: per teacher (slots, booked, attended, absent) and
     * per class (children, children with a booking, children who came).
     * A Vice Principal sees the sections of their wing.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, PtmMeeting $meeting): array
    {
        $sections = $this->people->sections($meeting);
        if (! $this->access->allows($user, 'ptm.summary')) {
            $wings = $user->accessScope()['wings'];
            $sections = $sections->filter(fn ($s) => in_array($s->wing, $wings, true))->values();
        }
        $sectionLabels = $sections->pluck('label')->all();
        $id = (string) $meeting->getKey();
        $slots = PtmSlot::query()->where('meeting_id', $id)->get();
        $bookings = PtmBooking::query()->where('meeting_id', $id)->where('active', true)->whereIn('section_label', $sectionLabels)->get();

        $teachers = [];
        foreach ($slots->groupBy('teacher_id') as $teacherId => $rows) {
            $mine = $bookings->where('teacher_id', $teacherId);
            if ($mine->isEmpty() && ! $this->access->allows($user, 'ptm.summary')) {
                continue;
            }
            $teachers[] = [
                'teacher' => $rows->first()?->teacher_name, 'slots' => $rows->count(), 'booked' => $mine->count(),
                'attended' => $mine->where('attendance', 'attended')->count(), 'absent' => $mine->where('attendance', 'absent')->count(),
            ];
        }
        usort($teachers, fn ($a, $b) => strcmp((string) $a['teacher'], (string) $b['teacher']));

        $year = AcademicYear::current();
        $classes = [];
        foreach ($sections as $section) {
            $children = $year instanceof AcademicYear ? Enrolment::query()->where('year_id', (string) $year->getKey())->where('section_id', (string) $section->getKey())->count() : 0;
            $here = $bookings->where('section_label', $section->label);
            $classes[] = [
                'section' => $section->label, 'children' => $children, 'booked' => $here->pluck('student_id')->unique()->count(),
                'attended' => $here->where('attendance', 'attended')->pluck('student_id')->unique()->count(),
            ];
        }
        usort($classes, fn ($a, $b) => strcmp($a['section'], $b['section']));

        return ['meeting' => self::presentMeeting($meeting), 'teachers' => $teachers, 'classes' => $classes];
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentMeeting(PtmMeeting $m): array
    {
        return ['id' => (string) $m->getKey(), 'title' => $m->title, 'date' => $m->date, 'starts' => $m->starts, 'ends' => $m->ends, 'classes' => $m->class_names, 'class_ids' => $m->class_ids];
    }

    private function assertMayBookFor(User $parent, PtmMeeting $meeting, PtmSlot $slot, string $studentId): Student
    {
        if (! in_array($studentId, $parent->accessScope()['children'], true) || ! $this->access->holds($parent, 'ptm.book')) {
            throw new ApiException('not_found', 'The record was not found.', 404);
        }
        $section = $this->people->childSection($meeting, $studentId);
        if ($section === null) {
            throw new ApiException('ptm_child_not_invited', "This meeting is not for your child's class.", 422);
        }
        if (! in_array($slot->teacher_id, $this->people->childTeachers((string) $section->getKey(), $studentId), true)) {
            throw new ApiException('ptm_not_childs_teacher', 'This teacher does not teach your child.', 422);
        }

        return Student::query()->findOrFail($studentId);
    }

    private function assertFree(PtmSlot $slot, PtmMeeting $meeting, string $studentId, ?string $except): void
    {
        $taken = PtmBooking::query()->where('slot_id', (string) $slot->getKey())->where('active', true)->exists();
        if ($taken) {
            throw new ApiException('ptm_slot_taken', 'Someone has just booked this slot. Choose another.', 409);
        }
        $already = PtmBooking::query()->where('meeting_id', (string) $meeting->getKey())->where('teacher_id', $slot->teacher_id)->where('student_id', $studentId)->where('active', true)
            ->when($except !== null, fn ($q) => $q->where('_id', '!=', $except))->exists();
        if ($already) {
            throw new ApiException('ptm_already_booked', 'Your child already has a slot with this teacher. Move it instead.', 409);
        }
    }

    private function makeBooking(User $parent, PtmSlot $slot, Student $student): PtmBooking
    {
        $section = $this->people->childSection(PtmMeeting::query()->findOrFail($slot->meeting_id), (string) $student->getKey());

        return PtmBooking::create([
            'meeting_id' => $slot->meeting_id, 'slot_id' => (string) $slot->getKey(), 'teacher_id' => $slot->teacher_id,
            'student_id' => (string) $student->getKey(), 'student_name' => $student->name, 'section_label' => $section->label ?? '',
            'booked_by_id' => (string) $parent->getKey(), 'booked_by_name' => $parent->name, 'starts_at' => $slot->starts_at, 'active' => true,
        ]);
    }

    /**
     * A duplicate-key error from the unique indexes means someone else got there first.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function guarded(Closure $work): mixed
    {
        try {
            return $work();
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'E11000') || str_contains($e->getMessage(), 'duplicate key')) {
                throw new ApiException('ptm_slot_taken', 'Someone has just booked this slot. Choose another.', 409);
            }
            throw $e;
        }
    }

    private function assertOwnsBooking(User $parent, PtmBooking $booking): void
    {
        if (! in_array($booking->student_id, $parent->accessScope()['children'], true)) {
            throw new ApiException('not_found', 'The record was not found.', 404);
        }
    }

    private function assertBeforeCutoff(PtmBooking $booking): void
    {
        $hours = $this->settings()['change_cutoff_hours'];
        if ($this->clock->now()->utc()->addHours($hours) >= CarbonImmutable::instance($booking->starts_at)) {
            throw new ApiException('ptm_past_cutoff', "Bookings can be changed until {$hours} hours before the meeting. Please call the school.", 422, ['hours' => $hours]);
        }
    }

    private function assertFuture(PtmSlot $slot): void
    {
        if (CarbonImmutable::instance($slot->starts_at) <= $this->clock->now()->utc()) {
            throw new ApiException('ptm_slot_past', 'This slot has already started.', 422);
        }
    }

    private function tellTeacher(Tenant $tenant, PtmSlot $slot): void
    {
        $user = $slot->teacher_user_id !== null ? User::query()->find($slot->teacher_user_id) : null;
        if ($user instanceof User) {
            $this->notifier->notify($tenant, [$user], 'ptm.booking', 'A parent-teacher meeting booking has changed', null, '/ptm/'.$slot->meeting_id);
        }
    }
}
