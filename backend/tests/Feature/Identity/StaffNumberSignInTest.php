<?php

use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Models\User;
use App\Modules\People\Domain\Import\Spreadsheet;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use MongoDB\Driver\Exception\BulkWriteException;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;
use Tests\Concerns\TestData;

uses(RefreshMongoDatabase::class, CreatesSchools::class);

/*
| Staff sign in with their email or their staff number (employee_code, any
| letter case). The number finds the same account, so lockout, the single
| sign_in_failed answer and MFA all apply to that account.
*/

beforeEach(function () {
    $this->school = $this->activeSchool('STAFFNO-BPL');
    $this->tenant = $this->school['tenant'];
});

function staffNumberSignIn(object $test, string $login, string $password): TestResponse
{
    app('auth')->forgetGuards();

    return $test->postJson('/api/v1/auth/login', [
        'school_code' => 'STAFFNO-BPL',
        'login' => $login,
        'password' => $password,
        'device_name' => 'Test phone',
    ]);
}

function staffRecordFor(Tenant $tenant, User $user, string $code, string $status = Staff::STATUS_ACTIVE): Staff
{
    return app(TenantContext::class)->run($tenant->id, fn () => Staff::create([
        'employee_code' => $code,
        'name' => $user->name,
        'type' => 'teaching',
        'email' => $user->email,
        'user_id' => (string) $user->getKey(),
        'status' => $status,
    ]));
}

it('still signs staff in with their email', function () {
    $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
    staffRecordFor($this->tenant, $teacher, 'SPS-014');

    staffNumberSignIn($this, $teacher->email, TestData::PASSWORD)->assertOk()->assertJsonPath('data.user.id', (string) $teacher->getKey());
});

it('signs staff in with their staff number in any letter case', function (string $typed) {
    $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
    staffRecordFor($this->tenant, $teacher, 'SPS-014');

    staffNumberSignIn($this, $typed, TestData::PASSWORD)
        ->assertOk()
        ->assertJsonPath('data.user.id', (string) $teacher->getKey());
})->with(['SPS-014', 'sps-014', 'Sps-014', '  sps-014 ']);

it('treats regex characters in a typed staff number literally', function () {
    $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
    staffRecordFor($this->tenant, $teacher, 'SPS-014');

    staffNumberSignIn($this, 'SPS-.*', TestData::PASSWORD)->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
    staffNumberSignIn($this, '.*', TestData::PASSWORD)->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
});

it('does not let a parent or student account sign in through a staff number', function (Role $role) {
    $person = $this->schoolUser($this->tenant, $role, mfaEnabled: false);
    staffRecordFor($this->tenant, $person, 'SPS-099');

    staffNumberSignIn($this, 'SPS-099', TestData::PASSWORD)->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
})->with([Role::Parent, Role::Student]);

it('ignores an inactive staff record', function () {
    $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
    staffRecordFor($this->tenant, $teacher, 'SPS-020', Staff::STATUS_INACTIVE);

    staffNumberSignIn($this, 'SPS-020', TestData::PASSWORD)->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
});

it('answers a wrong password with sign_in_failed and counts it on the same account as the email', function () {
    $teacher = $this->schoolUser($this->tenant, Role::ClassTeacher, mfaEnabled: false);
    staffRecordFor($this->tenant, $teacher, 'SPS-031');

    // Five failures in all, mixed between the two logins: one account, one count.
    foreach (range(1, 3) as $i) {
        staffNumberSignIn($this, 'sps-031', "wrong-password-{$i}x")->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
    }
    foreach (range(4, 5) as $i) {
        staffNumberSignIn($this, $teacher->email, "wrong-password-{$i}x")->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
    }

    $this->inSchool($this->tenant, fn () => expect(User::query()->find($teacher->getKey())->isLocked())->toBeTrue());

    // Locked by either name: the right password gets the same answer.
    $byNumber = staffNumberSignIn($this, 'SPS-031', TestData::PASSWORD)->assertUnauthorized()->json();
    $byEmail = staffNumberSignIn($this, $teacher->email, TestData::PASSWORD)->assertUnauthorized()->json();
    expect($byNumber)->toBe($byEmail);
});

it('still asks for the MFA code when the account has it', function () {
    $clerk = $this->schoolUser($this->tenant, Role::Clerk, mfaEnabled: true);
    staffRecordFor($this->tenant, $clerk, 'SPS-040');

    $step = staffNumberSignIn($this, 'sps-040', TestData::PASSWORD)
        ->assertOk()
        ->assertJsonPath('data.mfa_required', true)
        ->assertJsonMissingPath('data.token');

    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/mfa/verify', ['challenge' => $step->json('data.challenge'), 'code' => $this->totp($clerk)])
        ->assertOk()
        ->assertJsonPath('data.user.id', (string) $clerk->getKey());
});

it('gives an unknown staff number the same answer as an unknown email', function () {
    $unknownNumber = staffNumberSignIn($this, 'SPS-404', 'any-password-123x')->assertUnauthorized()->json();
    $unknownEmail = staffNumberSignIn($this, 'nobody@staffno-bpl.test', 'any-password-123x')->assertUnauthorized()->json();

    expect($unknownNumber)->toBe($unknownEmail)->and($unknownNumber['error']['code'])->toBe('sign_in_failed');
});

it('does not find a staff number from another school', function () {
    $other = $this->activeSchool('OTHER-IDR');
    $teacher = $this->schoolUser($other['tenant'], Role::SubjectTeacher, mfaEnabled: false);
    staffRecordFor($other['tenant'], $teacher, 'SPS-050');

    staffNumberSignIn($this, 'SPS-050', TestData::PASSWORD)->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
});

describe('one staff number per school, whatever the letter case', function () {
    it('refuses a new staff member whose number differs from another only in letter case', function () {
        $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
        staffRecordFor($this->tenant, $teacher, 'SPS-007');

        $this->actingWithToken($this->school['chief'])->postJson('/api/v1/staff', ['name' => 'Copy Cat', 'employee_code' => 'sps-007'])
            ->assertStatus(422)->assertJsonPath('error.code', 'employee_code_taken');
        $this->actingWithToken($this->school['chief'])->postJson('/api/v1/staff', ['name' => 'Copy Cat', 'employee_code' => ' Sps-007 '])
            ->assertStatus(422)->assertJsonPath('error.code', 'employee_code_taken');

        $this->inSchool($this->tenant, fn () => expect(Staff::query()->count())->toBe(1));
    });

    it('never makes an automatic number that differs from a taken one only in letter case', function () {
        $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
        staffRecordFor($this->tenant, $teacher, 'emp-0002');

        $this->actingWithToken($this->school['chief'])->postJson('/api/v1/staff', ['name' => 'Auto Number'])
            ->assertCreated()->assertJsonPath('data.employee_code', 'EMP-0003');
    });

    it('refuses an imported number that differs from another only in letter case, in the school or the file', function () {
        Storage::fake('local');
        $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
        staffRecordFor($this->tenant, $teacher, 'SPS-007');

        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        Spreadsheet::write($path, ['employee_code', 'name (required)', 'designation', 'type', 'email', 'phone', 'joined_on', 'roles'], [
            ['sps-007', 'Same As Old', '', 'teaching', '', '', '', ''],
            ['NEW-1', 'First New', '', 'teaching', '', '', '', ''],
            ['new-1', 'Second New', '', 'teaching', '', '', '', ''],
        ]);
        $file = new UploadedFile($path, 'staff.xlsx', null, null, true);
        $id = $this->actingWithToken($this->school['chief'])->post('/api/v1/imports/staff', ['file' => $file], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');
        $rows = collect($this->actingWithToken($this->school['chief'])->getJson("/api/v1/imports/{$id}")->json('data.rows'))->keyBy('row');

        expect($rows[2]['status'])->toBe('error')
            ->and($rows[3]['status'])->toBe('ok')
            ->and($rows[4]['status'])->toBe('error');
    });

    it('finds nobody when old records hold the same number in two letter cases, unless one matches exactly', function () {
        $first = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
        $second = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
        $staff = app(TenantContext::class)->run($this->tenant->id, fn () => DB::connection('mongodb')->getCollection('staff'));

        // Records from before the rule: the case-insensitive index would refuse them now.
        $staff->dropIndex('tenant_employee_code_unique');
        try {
            staffRecordFor($this->tenant, $first, 'SPS-007');
            staffRecordFor($this->tenant, $second, 'sps-007');

            staffNumberSignIn($this, 'sps-007', TestData::PASSWORD)->assertOk()->assertJsonPath('data.user.id', (string) $second->getKey());
            staffNumberSignIn($this, 'SPS-007', TestData::PASSWORD)->assertOk()->assertJsonPath('data.user.id', (string) $first->getKey());

            // Ambiguous: nobody is found, so no failure is counted on either account.
            staffNumberSignIn($this, 'Sps-007', 'wrong-password-1x')->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
            staffNumberSignIn($this, 'Sps-007', TestData::PASSWORD)->assertUnauthorized()->assertJsonPath('error.code', 'sign_in_failed');
            $this->inSchool($this->tenant, fn () => expect(User::query()->whereIn('_id', [$first->getKey(), $second->getKey()])->get()->pluck('failed_sign_ins')->filter()->all())->toBe([]));
        } finally {
            $staff->deleteMany(['tenant_id' => $this->tenant->id]);
            $staff->createIndex(['tenant_id' => 1, 'employee_code' => 1], ['name' => 'tenant_employee_code_unique', 'unique' => true, 'collation' => ['locale' => 'en', 'strength' => 2]]);
        }
    });
});

it('has a case-insensitive unique index on the staff number, for two creates at once', function () {
    $teacher = $this->schoolUser($this->tenant, Role::SubjectTeacher, mfaEnabled: false);
    staffRecordFor($this->tenant, $teacher, 'SPS-008');

    expect(fn () => staffRecordFor($this->tenant, $teacher, 'sps-008'))->toThrow(BulkWriteException::class);
});
