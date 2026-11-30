<?php

namespace App\Modules\People\Http\Controllers;

use App\Modules\AcademicStructure\Domain\AllocationRights;
use App\Modules\AcademicStructure\Domain\Structure;
use App\Modules\AcademicStructure\Domain\TeacherAllocations;
use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Domain\StaffRecords;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Staff records.
 *
 *   GET   /staff ?status ?q                 the list (drafts included for those who approve)
 *   POST  /staff                            create (Chief/Principal: at once, with the account);
 *                                           a Clerk's request becomes a draft for the Principal
 *   GET   /staff/{id}                       profile, account, class and subjects this year
 *   PATCH /staff/{id}                       edit details and a Vice Principal's wings
 *   POST  /staff/{id}/approve               the Principal approves a draft: the account is made now
 *                                           { allocation? } changes the draft's classes and subjects first
 *   PUT   /staff/{id}/allocation            set an active teacher's classes and subjects (academic.manage)
 *                                           or academic.allocate (Staff Affairs: never their own)
 *   POST  /staff/allocation-preview         { staff_id?, allocation, exact? } whom each choice replaces
 *   POST  /staff/{id}/reject { reason }     the Principal rejects a draft
 *   POST  /staff/{id}/deactivate            access removed, record kept
 *
 * An allocation is { class_mentor_section_id?, teaching: [{ section_id, subject_id }] }
 * (TeacherAllocations). On POST /staff it is applied at once when the person
 * creates staff directly (and needs academic.manage, like School setup), or
 * kept on a Clerk's draft as a proposal.
 */
class StaffController
{
    public function __construct(private readonly StaffRecords $records) {}

    public function index(Request $request, AccessControl $access): JsonResponse
    {
        Gate::authorize('viewAnyStaff', Staff::class);

        $query = Staff::query()->orderBy('name');
        $status = $request->query('status');

        if (is_string($status) && in_array($status, [Staff::STATUS_DRAFT, Staff::STATUS_ACTIVE, Staff::STATUS_INACTIVE], true)) {
            $query->where('status', $status);
        }

        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $pattern = '/'.preg_quote($q, '/').'/i';
            $query->where(fn ($w) => $w->where('name', 'regex', $pattern)->orWhere('employee_code', 'regex', $pattern));
        }

        $users = User::query()->whereIn('_id', $query->clone()->pluck('user_id')->filter()->values()->all())->get()->keyBy(fn (User $u) => (string) $u->getKey());
        $staff = $query->get();
        $subjects = app(Structure::class)->subjectNamesByTeacher($staff->map(fn (Staff $s) => (string) $s->getKey())->all());

        return response()->json([
            'data' => $staff->map(fn (Staff $s) => $this->row($s, $users[$s->user_id ?? ''] ?? null, $subjects[(string) $s->getKey()] ?? []))->values(),
            'can' => [
                'create' => $access->allows($this->user($request), 'staff.create'),
                'draft' => $access->allows($this->user($request), 'staff.draft'),
                'approve' => $access->allows($this->user($request), 'staff.approve'),
            ],
        ]);
    }

    public function store(Request $request, AccessControl $access): JsonResponse
    {
        Gate::authorize('createStaff', Staff::class);

        $input = $request->validate(TeacherAllocations::rules() + [
            'employee_code' => ['nullable', 'string', 'max:30'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'designation' => ['nullable', 'string', 'max:80'],
            'type' => ['sometimes', Rule::in(['teaching', 'non_teaching'])],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20'],
            'joined_on' => ['nullable', 'date_format:Y-m-d'],
            'roles' => ['sometimes', 'array', 'max:5'],
            'roles.*' => ['string', 'max:40'],
            'wings' => ['sometimes', 'array'],
            'wings.*' => ['string', 'max:40'],
        ]);

        // Creating staff directly applies the classes and subjects at once, so it
        // needs what School setup needs (academic.manage or academic.allocate); a draft only proposes them.
        $allocation = TeacherAllocations::normalise($input['allocation'] ?? null);
        if (! TeacherAllocations::isEmpty($allocation) && $access->allows($this->user($request), 'staff.create')) {
            Gate::authorize('allocate', Section::class);
        }

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $result = $this->records->create($this->user($request), $tenant, $input);

        return response()->json(['data' => array_merge($this->profile($result['staff']), ['password_setup' => $result['password_setup']])], 201);
    }

    public function show(string $id): JsonResponse
    {
        $staff = Staff::query()->findOrFail($id);
        Gate::authorize('view', $staff);

        return response()->json(['data' => $this->profile($staff)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $staff = Staff::query()->findOrFail($id);
        Gate::authorize('update', $staff);

        $input = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:80'],
            'type' => ['sometimes', Rule::in(['teaching', 'non_teaching'])],
            'joined_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'wings' => ['sometimes', 'array'],
            'wings.*' => ['string', 'max:40'],
        ]);

        $staff->fill($input)->save();

        return response()->json(['data' => $this->profile($staff)]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $staff = Staff::query()->findOrFail($id);
        Gate::authorize('approve', $staff);
        $input = $request->validate(TeacherAllocations::rules());

        // The Principal may change the proposal before approving; without
        // "allocation" in the body the draft's own proposal is applied.
        $allocation = array_key_exists('allocation', $input)
            ? TeacherAllocations::normalise($input['allocation'])
            : TeacherAllocations::normalise($staff->proposed_allocation);
        if (! TeacherAllocations::isEmpty($allocation)) {
            Gate::authorize('allocate', Section::class);
        }

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $setup = $this->records->approve($this->user($request), $tenant, $staff, $allocation);

        return response()->json(['data' => array_merge($this->profile(Staff::query()->findOrFail($id)), ['password_setup' => $setup])]);
    }

    /**
     * Sets an active teacher's classes and subjects this year to exactly these
     * (academic.manage or academic.allocate; never one's own under the Staff
     * Affairs rule). The teachers concerned and the Principal(s) are told.
     */
    public function setAllocation(Request $request, string $id, TeacherAllocations $allocations, AllocationRights $rights): JsonResponse
    {
        $staff = Staff::query()->findOrFail($id);
        Gate::authorize('view', $staff);
        Gate::authorize('allocate', Section::class);

        $input = $request->validate(['allocation' => ['present', 'array']] + array_slice(TeacherAllocations::rules(), 1, null, true));

        if ($staff->status !== Staff::STATUS_ACTIVE) {
            throw new ApiException('staff_not_active', 'Classes and subjects can be given only to an active staff member.', 409);
        }

        $allocation = TeacherAllocations::normalise($input['allocation']);
        $affected = AllocationRights::affected($id, $allocations->preview($allocation, $id));
        $rights->assertMayChange($this->user($request), $affected);

        $before = $allocations->current($id);
        $allocations->apply($id, $allocation, exact: true);

        if ($allocations->current($id) != $before) {
            /** @var Tenant $tenant */
            $tenant = $request->attributes->get('tenant');
            $rights->notify($tenant, $this->user($request), $affected);
        }

        return response()->json(['data' => $this->profile($staff)]);
    }

    /**
     * What saving an allocation would do: whom each choice replaces (and,
     * with exact, what the teacher would lose), and any choice that is gone.
     * Nothing is written. Anyone who may see the school's structure may ask.
     */
    public function previewAllocation(Request $request, TeacherAllocations $allocations): JsonResponse
    {
        Gate::authorize('viewAny', Section::class);

        $input = $request->validate(['staff_id' => ['nullable', 'string', 'max:30'], 'exact' => ['sometimes', 'boolean']] + TeacherAllocations::rules());

        $staffId = $input['staff_id'] ?? null;
        if (is_string($staffId)) {
            Gate::authorize('view', Staff::query()->findOrFail($staffId));
        }

        return response()->json(['data' => $allocations->preview(TeacherAllocations::normalise($input['allocation'] ?? null), $staffId, (bool) ($input['exact'] ?? false))]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $staff = Staff::query()->findOrFail($id);
        Gate::authorize('approve', $staff);
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);

        $this->records->reject($this->user($request), $staff, $input['reason']);

        return response()->json(['data' => ['rejected' => true]]);
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        $staff = Staff::query()->findOrFail($id);
        Gate::authorize('deactivate', $staff);
        $this->records->deactivate($this->user($request), $staff);

        return response()->json(['data' => $this->profile($staff)]);
    }

    /**
     * @param  list<string>|null  $subjects  the subjects they teach this year (worked out when not given)
     * @return array<string, mixed>
     */
    private function row(Staff $s, ?User $user, ?array $subjects = null): array
    {
        $subjects ??= app(Structure::class)->subjectNamesByTeacher([(string) $s->getKey()])[(string) $s->getKey()] ?? [];

        return [
            'id' => (string) $s->getKey(),
            'employee_code' => $s->employee_code,
            'name' => $s->name,
            'designation' => $s->designation,
            'type' => $s->type,
            'email' => $s->email,
            'phone' => $s->phone,
            'status' => $s->status,
            'joined_on' => $s->joined_on,
            'wings' => $s->wings,
            'roles' => $user !== null ? $user->roles : [],
            // What they teach this year, shown beside "Subject Teacher".
            'subjects' => $subjects,
            'account' => $user === null ? null : ['status' => $user->status, 'mfa' => $user->mfaEnabled()],
            'requested_roles' => $s->requested_roles,
            'drafted_by' => $s->drafted_by,
            'proposed_allocation' => $s->status === Staff::STATUS_DRAFT && ! TeacherAllocations::isEmpty(TeacherAllocations::normalise($s->proposed_allocation))
                ? TeacherAllocations::normalise($s->proposed_allocation)
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(Staff $staff): array
    {
        $user = is_string($staff->user_id) ? User::query()->find($staff->user_id) : null;
        $year = AcademicYear::current();
        $classOf = [];
        $teaches = [];

        if ($year instanceof AcademicYear) {
            $classOf = Section::query()->where('year_id', (string) $year->getKey())->where('class_teacher_id', (string) $staff->getKey())->pluck('label')->all();
            $assignments = TeachingAssignment::query()->where('year_id', (string) $year->getKey())->where('teacher_id', (string) $staff->getKey())->get();
            $teaches = app(Structure::class)->presentAssignments($assignments);
        }

        $allocations = app(TeacherAllocations::class);
        $current = $year instanceof AcademicYear ? $allocations->current((string) $staff->getKey()) : null;
        $row = $this->row($staff, $user instanceof User ? $user : null);

        return array_merge($row, [
            'class_teacher_of' => $classOf,
            'teaches' => $teaches,
            // The form's starting point: this year's classes and subjects.
            'allocation' => $current === null ? null : ['class_mentor_section_id' => $current['class_mentor_section_id'], 'teaching' => $current['teaching']],
            // A draft's proposal, checked now (who it replaces, anything gone meanwhile).
            'proposed_allocation_preview' => $row['proposed_allocation'] !== null && $year instanceof AcademicYear
                ? $allocations->preview($row['proposed_allocation'], (string) $staff->getKey())
                : null,
            'custom' => $staff->custom,
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }
}
