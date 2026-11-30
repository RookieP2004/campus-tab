<?php

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Communication\Models\Notification;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Models\SchoolRole;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| The Staff Affairs duty: the Principal gives it to non-teaching staff; the
| holder changes any teacher's Class Mentor section and subject-section
| pairs from the staff profile and School setup (academic.allocate), never
| their own. The teachers concerned and the Principal are told.
*/

beforeEach(function () {
    Mail::fake();
    $this->school = $this->activeSchool('AFFAIRS-BPL');
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->sections = $this->makeClass($this->tenant, '8', ['A', 'B']);
    $this->maths = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->teacher = $this->staffMember($this->tenant, Role::SubjectTeacher, ['name' => 'Kavita Rao']);
    $this->other = $this->staffMember($this->tenant, Role::SubjectTeacher, ['name' => 'Anil Verma']);

    // A Clerk who holds the duty (a staff record of their own, so the self rule can be tried).
    $this->holder = $this->staffMember($this->tenant, Role::Clerk);
    $this->inSchool($this->tenant, fn () => $this->holder['user']->forceFill(['roles' => ['clerk', 'staff_affairs']])->save());
    $this->plainClerk = $this->staffMember($this->tenant, Role::Clerk);

    $this->a = (string) $this->sections['A']->getKey();
    $this->b = (string) $this->sections['B']->getKey();
    $this->mathId = (string) $this->maths->getKey();
    $this->teacherId = (string) $this->teacher['staff']->getKey();
    $this->holderStaffId = (string) $this->holder['staff']->getKey();
});

function allocationNotices(object $test, User $user): int
{
    return $test->inSchool($test->tenant, fn () => Notification::query()->where('user_id', (string) $user->getKey())->where('type', 'academic.allocation')->count());
}

describe('giving the duty', function () {
    it('is a seeded duty with only structure viewing, allocating and staff viewing', function () {
        $role = $this->inSchool($this->tenant, fn () => SchoolRole::query()->where('name', 'staff_affairs')->firstOrFail());

        expect($role->level)->toBeNull()
            ->and($role->duty)->toBe('staff_affairs')
            ->and($role->label)->toBe('Staff Affairs')
            ->and(collect($role->permissions)->sort()->values()->all())->toBe(['academic.allocate:school', 'academic.view:school', 'staff.view:school'])
            ->and(config('permissions.roles.principal.permissions'))->toContain('academic.allocate:school')
            ->and(config('permissions.roles.chief.permissions'))->toContain('academic.allocate:school');

        $this->actingWithToken($this->chief, steppedUp: true)
            ->putJson('/api/v1/roles/staff_affairs', ['permissions' => ['academic.allocate:school', 'academic.manage:school']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'duty_limited');
    });

    it('lets the Principal give it to a Clerk or other non-teaching staff', function (Role $role) {
        $member = $this->schoolUser($this->tenant, $role, mfaEnabled: $role->level() >= 60);

        $this->actingWithToken($this->principal['user'], steppedUp: true)
            ->putJson("/api/v1/users/{$member->getKey()}/roles", ['roles' => [$role->value, 'staff_affairs']])
            ->assertOk()
            ->assertJsonPath('data.roles', [$role->value, 'staff_affairs']);
    })->with([Role::Clerk, Role::Staff]);

    it('refuses it to a teacher, and refuses making a holder a teacher', function () {
        $this->actingWithToken($this->principal['user'], steppedUp: true)
            ->putJson("/api/v1/users/{$this->teacher['user']->getKey()}/roles", ['roles' => ['subject_teacher', 'staff_affairs']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'duty_not_eligible');

        $this->actingWithToken($this->principal['user'], steppedUp: true)
            ->putJson("/api/v1/users/{$this->holder['user']->getKey()}/roles", ['roles' => ['clerk', 'staff_affairs', 'class_teacher']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'duty_not_eligible');

        // Nor through a new staff account or a Clerk's draft.
        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff', ['name' => 'Mixed Roles', 'email' => 'mixed@affairs-bpl.test', 'roles' => ['class_teacher', 'staff_affairs']])
            ->assertStatus(422)->assertJsonPath('error.code', 'duty_not_eligible');
        $this->actingWithToken($this->plainClerk['user'])->postJson('/api/v1/staff', ['name' => 'Mixed Draft', 'roles' => ['subject_teacher', 'staff_affairs']])
            ->assertStatus(422)->assertJsonPath('error.code', 'duty_not_eligible');
    });

    it('is not something a Clerk can give', function () {
        $this->actingWithToken($this->plainClerk['user'], steppedUp: true)
            ->putJson("/api/v1/users/{$this->plainClerk['user']->getKey()}/roles", ['roles' => ['clerk', 'staff_affairs']])
            ->assertForbidden();
    });

    it('reaches existing schools through identity:sync-roles --with-new-permissions', function () {
        // As if the school was set up before the duty existed.
        $this->inSchool($this->tenant, function () {
            DB::connection('mongodb')->getCollection('roles')->deleteOne(['tenant_id' => $this->tenant->id, 'name' => 'staff_affairs']);
            $principal = SchoolRole::query()->where('name', 'principal')->firstOrFail();
            $without = array_values(array_diff($principal->permissions, ['academic.allocate:school']));
            $principal->forceFill(['permissions' => $without, 'seeded_permissions' => $without])->save();
        });

        expect(Artisan::call('identity:sync-roles', ['code' => 'AFFAIRS-BPL', '--with-new-permissions' => true]))->toBe(0);

        $this->inSchool($this->tenant, function () {
            expect(SchoolRole::query()->where('name', 'staff_affairs')->firstOrFail()->duty)->toBe('staff_affairs')
                ->and(SchoolRole::query()->where('name', 'principal')->firstOrFail()->permissions)->toContain('academic.allocate:school');
        });
    });
});

describe('the holder allocates', function () {
    it('sets a teacher\'s classes and subjects from the profile: audited, teacher and Principal told', function () {
        $allocation = ['class_mentor_section_id' => $this->a, 'teaching' => [['section_id' => $this->b, 'subject_id' => $this->mathId]]];

        $this->actingWithToken($this->holder['user'])->postJson('/api/v1/staff/allocation-preview', ['allocation' => $allocation, 'staff_id' => $this->teacherId, 'exact' => true])
            ->assertOk();

        $this->actingWithToken($this->holder['user'])->putJson("/api/v1/staff/{$this->teacherId}/allocation", ['allocation' => $allocation])
            ->assertOk()
            ->assertJsonPath('data.class_teacher_of', ['8-A'])
            ->assertJsonCount(1, 'data.teaches');

        $actor = (string) $this->holder['user']->getKey();
        $this->inSchool($this->tenant, function () use ($actor) {
            expect(AuditLog::query()->where('entity', 'sections')->where('entity_id', $this->a)->where('actor_id', $actor)->exists())->toBeTrue()
                ->and(AuditLog::query()->where('entity', 'teaching_assignments')->where('actor_id', $actor)->count())->toBe(1);
        });

        expect(allocationNotices($this, $this->teacher['user']))->toBe(1)
            ->and(allocationNotices($this, $this->principal['user']))->toBe(1)
            ->and(allocationNotices($this, $this->holder['user']))->toBe(0);

        $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('user_id', (string) $this->principal['user']->getKey())->value('title'))->toContain('Kavita Rao'));
    });

    it('changes a section\'s Class Mentor and teaching assignments in School setup, and tells whoever loses one', function () {
        $this->makeClassTeacher($this->tenant, $this->sections['A'], $this->other['staff']);

        $this->actingWithToken($this->holder['user'])->patchJson("/api/v1/sections/{$this->a}", ['class_teacher_id' => $this->teacherId])
            ->assertOk();
        $this->inSchool($this->tenant, fn () => expect(Section::query()->findOrFail($this->a)->class_teacher_id)->toBe($this->teacherId));

        $id = $this->actingWithToken($this->holder['user'])->postJson('/api/v1/teaching-assignments', ['section_id' => $this->b, 'subject_id' => $this->mathId, 'teacher_id' => $this->teacherId])
            ->assertCreated()->json('data.id');

        $this->actingWithToken($this->holder['user'])->deleteJson("/api/v1/teaching-assignments/{$id}")->assertOk();

        expect(allocationNotices($this, $this->teacher['user']))->toBe(3)
            ->and(allocationNotices($this, $this->other['user']))->toBe(1)
            ->and(allocationNotices($this, $this->principal['user']))->toBe(3);

        $actor = (string) $this->holder['user']->getKey();
        $this->inSchool($this->tenant, fn () => expect(AuditLog::query()->where('entity', 'teaching_assignments')->where('actor_id', $actor)->count())->toBeGreaterThanOrEqual(2));
    });

    it('may change only the Class Mentor of a section, not its name, room or wing, nor anything else in setup', function () {
        $this->actingWithToken($this->holder['user'])->patchJson("/api/v1/sections/{$this->a}", ['class_teacher_id' => $this->teacherId, 'room' => '12'])
            ->assertForbidden();
        $this->actingWithToken($this->holder['user'])->postJson('/api/v1/subjects', ['code' => 'ART', 'name' => 'Art'])
            ->assertForbidden();
    });
});

describe('the self rule', function () {
    it('refuses the holder their own classes and subjects in every path', function () {
        $this->actingWithToken($this->holder['user'])->putJson("/api/v1/staff/{$this->holderStaffId}/allocation", ['allocation' => ['class_mentor_section_id' => $this->a, 'teaching' => []]])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');

        $this->actingWithToken($this->holder['user'])->patchJson("/api/v1/sections/{$this->a}", ['class_teacher_id' => $this->holderStaffId])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');

        $this->actingWithToken($this->holder['user'])->postJson('/api/v1/teaching-assignments', ['section_id' => $this->a, 'subject_id' => $this->mathId, 'teacher_id' => $this->holderStaffId])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');

        $this->inSchool($this->tenant, fn () => expect(TeachingAssignment::query()->where('teacher_id', $this->holderStaffId)->count())->toBe(0)
            ->and(Section::query()->findOrFail($this->a)->class_teacher_id)->toBeNull());
    });

    it('refuses taking the holder\'s own section or pair away too', function () {
        $own = $this->assignTeacher($this->tenant, $this->sections['B'], $this->maths, $this->holder['staff']);
        $this->makeClassTeacher($this->tenant, $this->sections['A'], $this->holder['staff']);

        $this->actingWithToken($this->holder['user'])->postJson('/api/v1/teaching-assignments', ['section_id' => $this->b, 'subject_id' => $this->mathId, 'teacher_id' => $this->teacherId])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');
        $this->actingWithToken($this->holder['user'])->deleteJson("/api/v1/teaching-assignments/{$own->getKey()}")
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');
        $this->actingWithToken($this->holder['user'])->patchJson("/api/v1/sections/{$this->a}", ['class_teacher_id' => null])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');
        $this->actingWithToken($this->holder['user'])->putJson("/api/v1/staff/{$this->teacherId}/allocation", ['allocation' => ['class_mentor_section_id' => $this->a, 'teaching' => []]])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');
    });
});

describe('everyone else', function () {
    it('refuses a Clerk without the duty in every path', function () {
        $this->actingWithToken($this->plainClerk['user'])->putJson("/api/v1/staff/{$this->teacherId}/allocation", ['allocation' => ['teaching' => []]])
            ->assertForbidden();
        $this->actingWithToken($this->plainClerk['user'])->patchJson("/api/v1/sections/{$this->a}", ['class_teacher_id' => $this->teacherId])
            ->assertForbidden();
        $this->actingWithToken($this->plainClerk['user'])->postJson('/api/v1/teaching-assignments', ['section_id' => $this->a, 'subject_id' => $this->mathId, 'teacher_id' => $this->teacherId])
            ->assertForbidden();
    });

    it('keeps academic.manage working for the Principal, who sends no notices for it', function () {
        $this->actingWithToken($this->principal['user'])->putJson("/api/v1/staff/{$this->teacherId}/allocation", ['allocation' => ['class_mentor_section_id' => $this->a, 'teaching' => []]])
            ->assertOk();
        $this->actingWithToken($this->principal['user'])->patchJson("/api/v1/sections/{$this->b}", ['class_teacher_id' => $this->teacherId, 'room' => '14'])
            ->assertOk();

        expect(allocationNotices($this, $this->teacher['user']))->toBe(0);
    });
});

describe('no escalation for the holder', function () {
    it('refuses changing the classes and subjects of anyone above the teachers whom the holder does not outrank', function (Role $role) {
        $senior = $this->staffMember($this->tenant, $role);
        $seniorId = (string) $senior['staff']->getKey();
        $pair = $this->assignTeacher($this->tenant, $this->sections['B'], $this->maths, $senior['staff']);
        $this->makeClassTeacher($this->tenant, $this->sections['A'], $senior['staff']);

        // Stripping their pairs from the profile, or making them a Class Mentor.
        $this->actingWithToken($this->holder['user'])->putJson("/api/v1/staff/{$seniorId}/allocation", ['allocation' => ['class_mentor_section_id' => null, 'teaching' => []]])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_outranked');
        // Moving their section or pair to a teacher, or deleting their pair, in School setup.
        $this->actingWithToken($this->holder['user'])->patchJson("/api/v1/sections/{$this->a}", ['class_teacher_id' => $this->teacherId])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_outranked');
        $this->actingWithToken($this->holder['user'])->postJson('/api/v1/teaching-assignments', ['section_id' => $this->b, 'subject_id' => $this->mathId, 'teacher_id' => $this->teacherId])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_outranked');
        $this->actingWithToken($this->holder['user'])->deleteJson("/api/v1/teaching-assignments/{$pair->getKey()}")
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_outranked');

        $this->inSchool($this->tenant, fn () => expect(TeachingAssignment::query()->where('teacher_id', $seniorId)->count())->toBe(1)
            ->and(Section::query()->findOrFail($this->a)->class_teacher_id)->toBe($seniorId));
    })->with([Role::Principal, Role::VicePrincipal, Role::Clerk, Role::Chief]);

    it('still lets a holder of a lower level allocate teachers', function () {
        $low = $this->staffMember($this->tenant, Role::Staff);
        $this->inSchool($this->tenant, fn () => $low['user']->forceFill(['roles' => ['staff', 'staff_affairs']])->save());

        $this->actingWithToken($low['user'])->putJson("/api/v1/staff/{$this->teacherId}/allocation", ['allocation' => ['class_mentor_section_id' => $this->a, 'teaching' => []]])
            ->assertOk();
    });
});

describe('the self rule on the other paths', function () {
    beforeEach(function () {
        // A Principal who also holds the duty is bound by the self rule.
        $this->inSchool($this->tenant, fn () => $this->principal['user']->forceFill(['roles' => ['principal', 'staff_affairs']])->save());
        $this->principalStaffId = (string) $this->principal['staff']->getKey();
    });

    it('refuses making oneself Class Mentor of a new section', function () {
        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/sections', ['class_id' => $this->sections['A']->class_id, 'name' => 'C', 'class_teacher_id' => $this->principalStaffId])
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');

        $this->inSchool($this->tenant, fn () => expect(Section::query()->where('name', 'C')->exists())->toBeFalse());
    });

    it('tells the new Class Mentor when a bound person sets one on a new section', function () {
        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/sections', ['class_id' => $this->sections['A']->class_id, 'name' => 'C', 'class_teacher_id' => $this->teacherId])
            ->assertCreated();

        expect(allocationNotices($this, $this->teacher['user']))->toBe(1);
    });

    it('refuses taking the own pair or section through a new staff member or an approved draft', function () {
        $this->assignTeacher($this->tenant, $this->sections['B'], $this->maths, $this->principal['staff']);
        $this->makeClassTeacher($this->tenant, $this->sections['A'], $this->principal['staff']);

        $this->actingWithToken($this->principal['user'])->postJson('/api/v1/staff', [
            'name' => 'New Teacher', 'email' => 'new.teacher@affairs-bpl.test', 'roles' => ['subject_teacher'],
            'allocation' => ['teaching' => [['section_id' => $this->b, 'subject_id' => $this->mathId]]],
        ])->assertForbidden()->assertJsonPath('error.code', 'allocation_self');

        $draft = $this->actingWithToken($this->plainClerk['user'])->postJson('/api/v1/staff', [
            'name' => 'Draft Teacher', 'email' => 'draft.teacher@affairs-bpl.test', 'roles' => ['class_teacher'],
            'allocation' => ['class_mentor_section_id' => $this->a, 'teaching' => []],
        ])->assertCreated()->json('data.id');

        $this->actingWithToken($this->principal['user'])->postJson("/api/v1/staff/{$draft}/approve")
            ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');

        $this->inSchool($this->tenant, fn () => expect(TeachingAssignment::query()->where('teacher_id', $this->principalStaffId)->count())->toBe(1)
            ->and(Section::query()->findOrFail($this->a)->class_teacher_id)->toBe($this->principalStaffId));
    });
});

describe('custom roles beside the duty', function () {
    it('refuses the duty beside a custom role that acts on a class or subject', function (string $permission) {
        $this->actingWithToken($this->chief, steppedUp: true)
            ->postJson('/api/v1/roles', ['name' => 'tutor', 'label' => 'Tutor', 'level' => 45, 'permissions' => [$permission]])
            ->assertCreated();

        $this->actingWithToken($this->principal['user'], steppedUp: true)
            ->putJson("/api/v1/users/{$this->holder['user']->getKey()}/roles", ['roles' => ['clerk', 'staff_affairs', 'tutor']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'duty_not_eligible');
    })->with(['attendance.mark:class', 'marks.enter:subject']);

    it('allows the duty beside a custom role with no class or subject rights', function () {
        $this->actingWithToken($this->chief, steppedUp: true)
            ->postJson('/api/v1/roles', ['name' => 'librarian', 'label' => 'Librarian', 'level' => 35, 'permissions' => ['academic.view:school']])
            ->assertCreated();

        $this->actingWithToken($this->principal['user'], steppedUp: true)
            ->putJson("/api/v1/users/{$this->holder['user']->getKey()}/roles", ['roles' => ['clerk', 'staff_affairs', 'librarian']])
            ->assertOk();

        // The role cannot later be turned into a teacher role while the holder has both.
        $this->actingWithToken($this->chief, steppedUp: true)
            ->putJson('/api/v1/roles/librarian', ['permissions' => ['academic.view:school', 'attendance.mark:class']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'duty_not_eligible');
        $this->actingWithToken($this->chief, steppedUp: true)
            ->putJson('/api/v1/roles/librarian', ['permissions' => ['academic.view:school'], 'label' => 'School librarian'])
            ->assertOk();
    });
});
