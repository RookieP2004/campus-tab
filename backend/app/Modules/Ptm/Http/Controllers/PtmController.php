<?php

namespace App\Modules\Ptm\Http\Controllers;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Ptm\Domain\Ptm;
use App\Modules\Ptm\Domain\PtmPeople;
use App\Modules\Ptm\Models\PtmBooking;
use App\Modules\Ptm\Models\PtmMeeting;
use App\Modules\Ptm\Models\PtmSlot;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Parent-teacher meetings.
 *
 *   GET    /ptm/meetings                       the meetings that concern you
 *   GET    /ptm/classes                        classes to choose from (office)
 *   POST   /ptm/meetings { title, date, starts, ends, class_ids[] }      the Principal or the Clerk
 *   DELETE /ptm/meetings/{id}                  to the recycle bin, while nobody has booked
 *   GET    /ptm/meetings/{id}                  what you see of it: your slots and bookings (teacher), your
 *                                              children's teachers and free slots (parent), counts (office)
 *   POST   /ptm/meetings/{id}/slots { starts, ends, minutes }            a teacher's own slots
 *   DELETE /ptm/slots/{id}                     a teacher's own unbooked slot
 *   POST   /ptm/bookings { slot_id, student_id }                         a parent books
 *   POST   /ptm/bookings/{id}/move { slot_id } · /cancel                 until the cut-off
 *   POST   /ptm/bookings/{id}/attendance { attended }                    the teacher, on the day
 *   GET    /ptm/meetings/{id}/summary          the Principal (a Vice Principal: their wing)
 */
class PtmController
{
    public function __construct(
        private readonly Ptm $ptm,
        private readonly PtmPeople $people,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $since = CarbonImmutable::now('Asia/Kolkata')->subDays(30)->toDateString();
        $rows = PtmMeeting::query()->where('date', '>=', $since)->orderBy('date')->get()->filter(fn (PtmMeeting $m) => $this->role($user, $m) !== null);

        return response()->json([
            'data' => $rows->map(fn (PtmMeeting $m) => Ptm::presentMeeting($m) + ['role' => $this->role($user, $m)])->values(),
            'can' => ['manage' => $this->access->allows($user, 'ptm.manage')],
        ]);
    }

    public function classes(Request $request): JsonResponse
    {
        Gate::authorize('manage', PtmMeeting::class);
        $year = AcademicYear::current();

        return response()->json(['data' => SchoolClass::query()->where('year_id', $year instanceof AcademicYear ? (string) $year->getKey() : '')->orderBy('order')->get()
            ->map(fn ($c) => ['id' => (string) $c->getKey(), 'name' => $c->name])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        Gate::authorize('manage', PtmMeeting::class);
        /** @var array{title: string, date: string, starts: string, ends: string, class_ids: list<string>} $input */
        $input = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:120'],
            'date' => ['required', 'date_format:Y-m-d'],
            'starts' => ['required', 'date_format:H:i'],
            'ends' => ['required', 'date_format:H:i'],
            'class_ids' => ['required', 'array', 'min:1', 'max:30'],
            'class_ids.*' => ['string', 'max:30'],
        ]);

        return response()->json(['data' => Ptm::presentMeeting($this->ptm->createMeeting($user, $this->tenant($request), $input))], 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage', PtmMeeting::class);
        $this->ptm->deleteMeeting(PtmMeeting::query()->findOrFail($id));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $this->user($request);
        $meeting = PtmMeeting::query()->findOrFail($id);
        $role = $this->role($user, $meeting) ?? throw new ApiException('not_found', 'The record was not found.', 404);
        $data = Ptm::presentMeeting($meeting) + [
            'role' => $role,
            'cutoff_hours' => $this->ptm->settings()['change_cutoff_hours'],
            'can' => [
                'manage' => $this->access->allows($user, 'ptm.manage'),
                'summary' => $this->access->holds($user, 'ptm.summary'),
            ],
        ];

        $staff = $this->people->staffOf($user);
        if ($staff instanceof Staff && $this->access->holds($user, 'ptm.slots') && $this->people->teacherSections($meeting, (string) $staff->getKey()) !== []) {
            $slots = PtmSlot::query()->where('meeting_id', $id)->where('teacher_id', (string) $staff->getKey())->orderBy('starts')->get();
            $bookings = PtmBooking::query()->where('meeting_id', $id)->where('teacher_id', (string) $staff->getKey())->where('active', true)->get()->keyBy('slot_id');
            $data['mine'] = $slots->map(fn (PtmSlot $s) => [
                'id' => (string) $s->getKey(), 'starts' => $s->starts, 'ends' => $s->ends,
                'booking' => isset($bookings[(string) $s->getKey()]) ? [
                    'id' => (string) $bookings[(string) $s->getKey()]->getKey(), 'student' => $bookings[(string) $s->getKey()]->student_name,
                    'section' => $bookings[(string) $s->getKey()]->section_label, 'parent' => $bookings[(string) $s->getKey()]->booked_by_name,
                    'attendance' => $bookings[(string) $s->getKey()]->attendance,
                ] : null,
            ])->values();
        }

        if ($this->access->holds($user, 'ptm.book')) {
            $data['children'] = $this->childrenView($user, $meeting);
        }

        return response()->json(['data' => $data]);
    }

    public function publishSlots(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'starts' => ['required', 'date_format:H:i'],
            'ends' => ['required', 'date_format:H:i'],
            'minutes' => ['required', 'integer', 'min:5', 'max:60'],
        ]);
        $slots = $this->ptm->publishSlots($this->user($request), $this->tenant($request), PtmMeeting::query()->findOrFail($id), $input['starts'], $input['ends'], (int) $input['minutes']);

        return response()->json(['data' => array_map(fn (PtmSlot $s) => ['id' => (string) $s->getKey(), 'starts' => $s->starts, 'ends' => $s->ends], $slots)], 201);
    }

    public function removeSlot(Request $request, string $id): JsonResponse
    {
        $this->ptm->removeSlot($this->user($request), PtmSlot::query()->findOrFail($id));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function book(Request $request): JsonResponse
    {
        $input = $request->validate(['slot_id' => ['required', 'string', 'max:30'], 'student_id' => ['required', 'string', 'max:30']]);
        $slot = PtmSlot::query()->find($input['slot_id']) ?? throw new ApiException('not_found', 'The record was not found.', 404);
        $booking = $this->ptm->book($this->user($request), $this->tenant($request), $slot, $input['student_id']);

        return response()->json(['data' => self::presentBooking($booking)], 201);
    }

    public function move(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['slot_id' => ['required', 'string', 'max:30']]);
        $slot = PtmSlot::query()->find($input['slot_id']) ?? throw new ApiException('not_found', 'The record was not found.', 404);
        $booking = $this->ptm->move($this->user($request), $this->tenant($request), PtmBooking::query()->findOrFail($id), $slot);

        return response()->json(['data' => self::presentBooking($booking)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => self::presentBooking($this->ptm->cancel($this->user($request), $this->tenant($request), PtmBooking::query()->findOrFail($id)))]);
    }

    public function attendance(Request $request, string $id): JsonResponse
    {
        $attended = (bool) $request->validate(['attended' => ['required', 'boolean']])['attended'];

        return response()->json(['data' => self::presentBooking($this->ptm->markAttendance($this->user($request), PtmBooking::query()->findOrFail($id), $attended))]);
    }

    public function summary(Request $request, string $id): JsonResponse
    {
        $user = $this->user($request);
        Gate::authorize('summary', PtmMeeting::class);

        return response()->json(['data' => $this->ptm->summary($user, PtmMeeting::query()->findOrFail($id))]);
    }

    /**
     * For a parent: each child in the meeting, their teachers, each
     * teacher's slots (free or taken, never by whom) and the child's booking.
     *
     * @return list<array<string, mixed>>
     */
    private function childrenView(User $user, PtmMeeting $meeting): array
    {
        $id = (string) $meeting->getKey();
        $cutoff = CarbonImmutable::now('UTC')->addHours($this->ptm->settings()['change_cutoff_hours']);
        $slots = PtmSlot::query()->where('meeting_id', $id)->orderBy('starts')->get()->groupBy('teacher_id');
        $taken = PtmBooking::query()->where('meeting_id', $id)->where('active', true)->pluck('slot_id')->map(fn ($s) => (string) $s)->all();
        $out = [];

        foreach (Student::query()->whereIn('_id', $user->accessScope()['children'])->orderBy('name')->get() as $child) {
            $section = $this->people->childSection($meeting, (string) $child->getKey());
            if ($section === null) {
                continue;
            }
            $mine = PtmBooking::query()->where('meeting_id', $id)->where('student_id', (string) $child->getKey())->where('active', true)->get()->keyBy('teacher_id');
            $teachers = [];
            foreach ($this->people->childTeachers((string) $section->getKey(), (string) $child->getKey()) as $teacherId) {
                $teacherSlots = $slots[$teacherId] ?? collect();
                $staff = Staff::query()->find($teacherId);
                $booking = $mine[$teacherId] ?? null;
                $teachers[] = [
                    'teacher_id' => $teacherId, 'name' => $staff->name ?? '',
                    'subjects' => $this->subjectsOf($teacherId, (string) $section->getKey(), $section->class_teacher_id === $teacherId),
                    'slots' => $teacherSlots->map(fn (PtmSlot $s) => [
                        'id' => (string) $s->getKey(), 'starts' => $s->starts, 'ends' => $s->ends,
                        'free' => ! in_array((string) $s->getKey(), $taken, true), 'mine' => $booking !== null && $booking->slot_id === (string) $s->getKey(),
                    ])->values()->all(),
                    'booking' => $booking instanceof PtmBooking ? self::presentBooking($booking) + ['can_change' => CarbonImmutable::instance($booking->starts_at) > $cutoff] : null,
                ];
            }
            $out[] = ['student_id' => (string) $child->getKey(), 'name' => $child->name, 'section' => $section->label, 'teachers' => $teachers];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function subjectsOf(string $teacherId, string $sectionId, bool $classTeacher): array
    {
        $year = AcademicYear::current();
        $subjects = $year instanceof AcademicYear
            ? Subject::query()->whereIn('_id', TeachingAssignment::query()->where('year_id', (string) $year->getKey())
                ->where('section_id', $sectionId)->where('teacher_id', $teacherId)->pluck('subject_id')->all())->pluck('name')->all()
            : [];

        return $classTeacher ? ['class_teacher', ...$subjects] : $subjects;
    }

    /** How this person takes part: office, teacher or parent; null when the meeting does not concern them. */
    private function role(User $user, PtmMeeting $meeting): ?string
    {
        if ($this->access->allows($user, 'ptm.manage') || $this->access->holds($user, 'ptm.summary')) {
            return 'office';
        }
        $staff = $this->people->staffOf($user);
        if ($staff instanceof Staff && $this->access->holds($user, 'ptm.slots') && $this->people->teacherSections($meeting, (string) $staff->getKey()) !== []) {
            return 'teacher';
        }
        if ($this->access->holds($user, 'ptm.book')) {
            $year = AcademicYear::current();
            $sections = $this->people->sections($meeting)->map(fn ($s) => (string) $s->getKey())->all();
            if ($year instanceof AcademicYear && Enrolment::query()->where('year_id', (string) $year->getKey())->whereIn('student_id', $user->accessScope()['children'])->whereIn('section_id', $sections)->exists()) {
                return 'parent';
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentBooking(PtmBooking $b): array
    {
        $slot = PtmSlot::query()->find($b->slot_id);

        return [
            'id' => (string) $b->getKey(), 'slot_id' => $b->slot_id, 'teacher_id' => $b->teacher_id, 'student_id' => $b->student_id, 'student' => $b->student_name,
            'starts' => $slot?->starts, 'ends' => $slot?->ends, 'date' => $slot?->date, 'active' => $b->active, 'attendance' => $b->attendance,
        ];
    }

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->attributes->get('tenant');

        return $tenant instanceof Tenant ? $tenant : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }
}
