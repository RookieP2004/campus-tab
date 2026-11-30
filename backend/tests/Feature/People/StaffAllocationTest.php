<?php

use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Domain\RoleRegistry;
use App\Modules\Identity\Models\SchoolRole;
use App\Modules\People\Models\Staff;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

beforeEach(function () {
    Mail::fake();
    $this->school = $this->activeSchool('ALLOC-BPL');
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->sections = $this->makeClass($this->tenant, '7', ['A', 'B']);
    $this->maths = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');
    $this->science = $this->makeSubject($this->tenant, 'SCI', 'Science');
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);

    $this->a = (string) $this->sections['A']->getKey();
    $this->b = (string) $this->sections['B']->getKey();
    $this->mathId = (string) $this->maths->getKey();
    $this->sciId = (string) $this->science->getKey();
});

function assignmentsOf(object $test, string $staffId): array
{
    return $test->inSchool($test->tenant, fn () => TeachingAssignment::query()->where('teacher_id', $staffId)->get()
        ->map(fn (TeachingAssignment $a) => $a->section_id.':'.$a->subject_id)->sort()->values()->all());
}

describe('Add staff with classes and subjects', function () {
    it('makes the Class Mentor and the teaching assignments at once, audited', function () {
        $id = $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff', [
            'name' => 'Meera Joshi', 'email' => 'meera@alloc-bpl.test', 'roles' => ['class_teacher'],
            'allocation' => [
                'class_mentor_section_id' => $this->a,
                'teaching' => [['section_id' => $this->a, 'subject_id' => $this->mathId], ['section_id' => $this->b, 'subject_id' => $this->mathId]],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.class_teacher_of', ['7-A'])
            ->assertJsonPath('data.allocation.class_mentor_section_id', $this->a)
            ->assertJsonCount(2, 'data.teaches')
            ->json('data.id');

        expect(assignmentsOf($this, $id))->toBe(collect([$this->a.':'.$this->mathId, $this->b.':'.$this->mathId])->sort()->values()->all());
        expect($this->inSchool($this->tenant, fn () => AuditLog::query()->where('entity', 'teaching_assignments')->count()))->toBe(2)
            ->and($this->inSchool($this->tenant, fn () => AuditLog::query()->where('entity', 'sections')->where('entity_id', $this->a)->exists()))->toBeTrue();
    });

    it('says whom a choice replaces before saving, then replaces them', function () {
        $old = $this->staffMember($this->tenant, Role::SubjectTeacher, ['name' => 'Old Teacher']);
        $this->assignTeacher($this->tenant, $this->sections['B'], $this->science, $old['staff']);
        $this->makeClassTeacher($this->tenant, $this->sections['B'], $old['staff']);

        $allocation = ['class_mentor_section_id' => $this->b, 'teaching' => [['section_id' => $this->b, 'subject_id' => $this->sciId], ['section_id' => $this->a, 'subject_id' => $this->sciId]]];

        $preview = $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff/allocation-preview', ['allocation' => $allocation])
            ->assertOk()->json('data');
        expect($preview['class_mentor']['replaces']['name'])->toBe('Old Teacher')
            ->and($preview['teaching'][0]['replaces']['name'])->toBe('Old Teacher')
            ->and($preview['teaching'][0]['section_label'])->toBe('7-B')
            ->and($preview['teaching'][0]['subject_name'])->toBe('Science')
            ->and($preview['teaching'][1]['replaces'])->toBeNull()
            ->and($preview['problems'])->toBe([]);

        $id = $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff', ['name' => 'New Teacher', 'allocation' => $allocation])
            ->assertCreated()->json('data.id');

        // One teacher per subject-section: the pair moved, it was not duplicated.
        expect(assignmentsOf($this, (string) $old['staff']->getKey()))->toBe([])
            ->and($this->inSchool($this->tenant, fn () => TeachingAssignment::query()->where('section_id', $this->b)->where('subject_id', $this->sciId)->count()))->toBe(1)
            ->and($this->sectionModel($this->tenant, $this->b)->class_teacher_id)->toBe($id);
    });

    it('refuses a section that is not in the current year and makes nothing', function () {
        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff', [
            'name' => 'Nobody Made', 'allocation' => ['teaching' => [['section_id' => str_repeat('a', 24), 'subject_id' => $this->mathId]]],
        ])->assertStatus(422)->assertJsonPath('error.code', 'allocation_invalid')
            ->assertJsonPath('error.details.problems.0.field', 'teaching.0.section_id');

        expect($this->inSchool($this->tenant, fn () => Staff::query()->where('name', 'Nobody Made')->exists()))->toBeFalse();
    });
});

describe('the Clerk\'s draft carries a proposal', function () {
    it('applies it only when the Principal approves, as the Principal changed it', function () {
        $old = $this->staffMember($this->tenant, Role::SubjectTeacher, ['name' => 'Old Teacher']);
        $this->assignTeacher($this->tenant, $this->sections['A'], $this->science, $old['staff']);

        $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/staff', [
            'name' => 'Draft Teacher', 'roles' => ['subject_teacher'],
            'allocation' => ['class_mentor_section_id' => $this->a, 'teaching' => [['section_id' => $this->a, 'subject_id' => $this->mathId]]],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.proposed_allocation.class_mentor_section_id', $this->a)
            ->json('data.id');

        // Nothing applied yet.
        expect(assignmentsOf($this, $id))->toBe([])
            ->and($this->sectionModel($this->tenant, $this->a)->class_teacher_id)->toBeNull();

        // The Principal sees the proposal checked now, and changes it before approving.
        $this->actingWithToken($this->principal['user'])->getJson("/api/v1/staff/{$id}")
            ->assertOk()->assertJsonPath('data.proposed_allocation_preview.class_mentor.section_label', '7-A');

        $changed = ['class_mentor_section_id' => null, 'teaching' => [['section_id' => $this->a, 'subject_id' => $this->sciId]]];
        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff/allocation-preview', ['allocation' => $changed, 'staff_id' => $id])
            ->assertOk()->assertJsonPath('data.teaching.0.replaces.name', 'Old Teacher');

        $this->actingWithToken($this->principal['user'])->postJson("/api/v1/staff/{$id}/approve", ['allocation' => $changed])
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.proposed_allocation', null)
            ->assertJsonPath('data.class_teacher_of', []);

        expect(assignmentsOf($this, $id))->toBe([$this->a.':'.$this->sciId])
            ->and(assignmentsOf($this, (string) $old['staff']->getKey()))->toBe([])
            ->and($this->sectionModel($this->tenant, $this->a)->class_teacher_id)->toBeNull()
            ->and($this->inSchool($this->tenant, fn () => Staff::query()->findOrFail($id)->proposed_allocation))->toBeNull();

        $audit = $this->inSchool($this->tenant, fn () => AuditLog::query()->where('action', 'staff.draft_approved')->firstOrFail());
        expect($audit->meta['allocation_changed'] ?? null)->toBeTrue();
    });

    it('applies the proposal as it is when the Principal approves without changes', function () {
        $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/staff', [
            'name' => 'Draft Teacher', 'allocation' => ['class_mentor_section_id' => $this->b, 'teaching' => []],
        ])->assertCreated()->json('data.id');

        $this->actingWithToken($this->principal['user'])->postJson("/api/v1/staff/{$id}/approve")
            ->assertOk()->assertJsonPath('data.class_teacher_of', ['7-B']);
    });

    it('checks the proposal again at approval: a section removed meanwhile is refused and nothing is approved', function () {
        $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/staff', [
            'name' => 'Draft Teacher', 'allocation' => ['teaching' => [['section_id' => $this->b, 'subject_id' => $this->mathId]]],
        ])->assertCreated()->json('data.id');

        $this->actingWithToken($this->chief)->deleteJson('/api/v1/sections/'.$this->b)->assertOk();

        $this->actingWithToken($this->principal['user'])->getJson("/api/v1/staff/{$id}")
            ->assertOk()->assertJsonPath('data.proposed_allocation_preview.problems.0.code', 'section_not_found');

        $this->actingWithToken($this->principal['user'])->postJson("/api/v1/staff/{$id}/approve")
            ->assertStatus(422)->assertJsonPath('error.code', 'allocation_invalid');
        expect($this->inSchool($this->tenant, fn () => Staff::query()->findOrFail($id)->status))->toBe('draft');

        // Dropping the gone pair lets it through.
        $this->actingWithToken($this->principal['user'])->postJson("/api/v1/staff/{$id}/approve", ['allocation' => ['teaching' => []]])
            ->assertOk()->assertJsonPath('data.status', 'active');
    });
});

describe('who may set classes and subjects', function () {
    it('refuses the Clerk the profile edit, and a staff creator without academic.manage', function () {
        $teacher = $this->staffMember($this->tenant, Role::SubjectTeacher);
        $id = (string) $teacher['staff']->getKey();

        $this->actingWithToken($this->clerk['user'])->putJson("/api/v1/staff/{$id}/allocation", ['allocation' => ['teaching' => []]])
            ->assertForbidden();

        // A role that may create staff but not manage the academic structure.
        $this->inSchool($this->tenant, function () {
            $role = SchoolRole::query()->where('name', 'vice_principal')->firstOrFail();
            $role->forceFill(['permissions' => array_values(array_unique([...$role->permissions, 'staff.create:school']))])->save();
            app(RoleRegistry::class)->flush();
        });
        $vp = $this->staffMember($this->tenant, Role::VicePrincipal);
        $this->actingWithToken($vp['user'])->postJson('/api/v1/staff', [
            'name' => 'Not Allowed', 'allocation' => ['class_mentor_section_id' => $this->a],
        ])->assertForbidden();
        $this->actingWithToken($vp['user'])->postJson('/api/v1/staff', ['name' => 'Allowed Without Classes'])->assertCreated();
    });

    it('lets the Principal set a teacher\'s classes and subjects exactly from the profile', function () {
        $teacher = $this->staffMember($this->tenant, Role::SubjectTeacher);
        $id = (string) $teacher['staff']->getKey();
        $this->assignTeacher($this->tenant, $this->sections['A'], $this->maths, $teacher['staff']);
        $this->makeClassTeacher($this->tenant, $this->sections['A'], $teacher['staff']);

        $allocation = ['class_mentor_section_id' => $this->b, 'teaching' => [['section_id' => $this->b, 'subject_id' => $this->sciId]]];
        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff/allocation-preview', ['allocation' => $allocation, 'staff_id' => $id, 'exact' => true])
            ->assertOk()->assertJsonPath('data.removes.class_mentor_of.0.section_label', '7-A')
            ->assertJsonCount(1, 'data.removes.teaching');

        $this->actingWithToken($this->principal['user'])->putJson("/api/v1/staff/{$id}/allocation", ['allocation' => $allocation])
            ->assertOk()->assertJsonPath('data.class_teacher_of', ['7-B'])->assertJsonPath('data.allocation.teaching.0.subject_id', $this->sciId);

        expect(assignmentsOf($this, $id))->toBe([$this->b.':'.$this->sciId])
            ->and($this->sectionModel($this->tenant, $this->a)->class_teacher_id)->toBeNull();

        // School setup sees the same records.
        $this->actingWithToken($this->principal['user'])->getJson('/api/v1/teaching-assignments')
            ->assertOk()->assertJsonPath('data.0.teacher_id', $id);
    });

    it('refuses a profile allocation for a draft', function () {
        $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/staff', ['name' => 'Draft Teacher'])->json('data.id');

        $this->actingWithToken($this->principal['user'])->putJson("/api/v1/staff/{$id}/allocation", ['allocation' => ['teaching' => []]])
            ->assertStatus(409)->assertJsonPath('error.code', 'staff_not_active');
    });
});
