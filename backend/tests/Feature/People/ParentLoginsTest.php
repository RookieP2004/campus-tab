<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Licensing\Domain\Seats;
use App\Modules\People\Domain\Import\Spreadsheet;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Support\Sms\SmsSender;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

/*
 * Parent logins are made automatically at admission (People\Domain\ParentLogins):
 * every guardian with a phone, on screen or by import, at once, never twice
 * for one phone, never using a seat, signing in by SMS code, sending nothing.
 */

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->school = $this->activeSchool('PLOG-BPL');
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->sections = $this->makeClass($this->tenant, '7', ['A']);
    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
});

/** @param list<array{name: string, phone?: string|null}> $guardians */
function plAdmit(object $test, string $name, array $guardians): TestResponse
{
    return $test->actingWithToken($test->clerk['user'])->postJson('/api/v1/students', [
        'name' => $name,
        'dob' => '2014-05-21',
        'gender' => 'female',
        'section_id' => (string) $test->sections['A']->getKey(),
        'guardians' => $guardians,
        'confirm_not_duplicate' => true,
    ]);
}

function plUsersWithPhone(object $test, string $phone): array
{
    return $test->inSchool($test->tenant, fn () => User::query()->withTrashed()->where('phone', $phone)->get()->all());
}

function plSetAutomatic(object $test, bool $on): void
{
    $test->inSchool($test->tenant, function () use ($test, $on): void {
        $configs = app(SchoolConfigService::class);
        $current = $configs->current();
        $body = $current->body;
        $body['sign_in']['automatic_parent_logins'] = $on;
        $configs->save($test->chief, $body, $current->version);
    });
}

it('gives each guardian with a phone a parent login at admission, shared by siblings, sending nothing', function () {
    $sms = app(SmsSender::class);
    $before = count($sms->messages);

    $aarav = plAdmit($this, 'Aarav Patel', [
        ['name' => 'Rakesh Patel', 'relation' => 'father', 'phone' => '+919811110001'],
        ['name' => 'Seema Patel', 'relation' => 'mother', 'phone' => '+919811110002'],
        ['name' => 'Grandfather', 'relation' => 'other'],
    ])->assertCreated()->json('data');
    $riya = plAdmit($this, 'Riya Patel', [['name' => 'Rakesh Patel', 'phone' => '+919811110001']])->assertCreated()->json('data');

    $father = plUsersWithPhone($this, '+919811110001');
    expect($father)->toHaveCount(1)
        ->and($father[0]->roles)->toBe(['parent'])
        ->and($father[0]->password)->toBeNull()
        ->and($father[0]->status)->toBe('active')
        ->and(plUsersWithPhone($this, '+919811110002'))->toHaveCount(1);

    $guardians = collect($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/students/{$aarav['id']}")->assertOk()->json('data.guardians'));
    expect($guardians->pluck('parent_login', 'name')->sortKeys()->all())->toBe(['Grandfather' => false, 'Rakesh Patel' => true, 'Seema Patel' => true]);

    // Nothing is sent to the parent; they ask for a code when they first sign in.
    expect(count($sms->messages))->toBe($before);

    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/otp/request', ['school_code' => 'PLOG-BPL', 'phone' => '+919811110001'])->assertStatus(202);
    preg_match('/(\d{6})/', (string) $sms->lastTo('+919811110001'), $m);
    $token = $this->postJson('/api/v1/auth/otp/verify', ['school_code' => 'PLOG-BPL', 'phone' => '+919811110001', 'code' => $m[1]])->assertOk()->json('data.token');

    $this->enrol($this->tenant, $this->sections['A'], 'Someone Else');
    app('auth')->forgetGuards();
    $names = collect($this->withToken($token)->getJson('/api/v1/students')->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
    expect($names)->toBe(['Aarav Patel', 'Riya Patel']);
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson("/api/v1/students/{$riya['id']}")->assertOk();
});

it('adds the Parent role to a teacher who is also a parent, never a second account', function () {
    $teacher = $this->staffMember($this->tenant, Role::ClassTeacher, ['phone' => '+919822220001']);
    $this->inSchool($this->tenant, fn () => $teacher['user']->forceFill(['phone' => '+919822220001'])->save());

    $id = plAdmit($this, 'Child Of Teacher', [['name' => 'The Teacher', 'phone' => '9822220001']])->assertCreated()->json('data.id');

    expect(plUsersWithPhone($this, '+919822220001'))->toHaveCount(1)
        ->and($this->freshUser($this->tenant, $teacher['user'])->roles)->toBe(['class_teacher', 'parent']);

    // Turning it off removes only the Parent role.
    $guardian = $this->guardianOf($this->tenant, $this->inSchool($this->tenant, fn () => Student::query()->findOrFail($id)));
    $this->actingWithToken($this->clerk['user'])->deleteJson('/api/v1/guardians/'.$guardian->getKey().'/parent-login')->assertOk()->assertJsonPath('data.parent_login_off', true);
    expect($this->freshUser($this->tenant, $teacher['user'])->roles)->toBe(['class_teacher'])
        ->and($this->freshUser($this->tenant, $teacher['user'])->status)->toBe('active');
});

it('never uses a staff seat', function () {
    $staffBefore = $this->inSchool($this->tenant, fn () => Seats::staffUsed());

    plAdmit($this, 'Seat Check', [['name' => 'Parent', 'phone' => '+919833330001']])->assertCreated();

    expect($this->inSchool($this->tenant, fn () => Seats::staffUsed()))->toBe($staffBefore)
        ->and(plUsersWithPhone($this, '+919833330001'))->toHaveCount(1);
});

describe('switching a turned-off parent login back on', function () {
    beforeEach(function () {
        $this->inSchool($this->tenant, fn () => $this->sections['A']->forceFill(['wing' => 'senior'])->save());
        $id = plAdmit($this, 'Aarav Patel', [['name' => 'Rakesh', 'phone' => '+919844440001']])->json('data.id');
        $this->guardian = $this->guardianOf($this->tenant, $this->inSchool($this->tenant, fn () => Student::query()->findOrFail($id)));
        $this->studentId = $id;
        $this->actingWithToken($this->clerk['user'])->deleteJson('/api/v1/guardians/'.$this->guardian->getKey().'/parent-login')->assertOk();
        $this->url = '/api/v1/guardians/'.$this->guardian->getKey().'/parent-login';
    });

    it('lets the office switch it back on from the guardian\'s record, with a reason, audited', function () {
        $card = collect($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/students/{$this->studentId}")->assertOk()->json('data.guardians'))->first();
        expect($card['parent_login'])->toBeFalse()->and($card['parent_login_off'])->toBeTrue()->and($card['can_switch_on'])->toBeTrue();

        $this->actingWithToken($this->clerk['user'])->postJson($this->url, [])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['reason']]]);
        $this->actingWithToken($this->clerk['user'])->postJson($this->url, ['reason' => 'Custody question settled; mother confirmed the number'])
            ->assertCreated()->assertJsonPath('data.parent_login', true)->assertJsonPath('data.parent_login_off', false);

        expect(plUsersWithPhone($this, '+919844440001'))->toHaveCount(1)
            ->and(plUsersWithPhone($this, '+919844440001')[0]->status)->toBe('active');
        $entry = $this->inSchool($this->tenant, fn () => AuditLog::query()->where('action', 'parent_login.switched_on')->where('entity_id', (string) $this->guardian->getKey())->first());
        expect($entry?->meta['reason'] ?? null)->toBe('Custody question settled; mother confirmed the number')
            ->and($entry?->actor_id)->toBe((string) $this->clerk['user']->getKey());

        // Already on: nothing to switch.
        $this->actingWithToken($this->clerk['user'])->postJson($this->url, ['reason' => 'Trying again'])->assertStatus(409)->assertJsonPath('error.code', 'parent_login_on');
    });

    it('lets the Principal, the Chief and the Vice Principal of the child\'s wing do it, nobody else', function () {
        $vpSenior = $this->staffMember($this->tenant, Role::VicePrincipal, ['wings' => ['senior']]);
        $vpPrimary = $this->staffMember($this->tenant, Role::VicePrincipal, ['wings' => ['primary']]);
        $mentor = $this->staffMember($this->tenant, Role::ClassTeacher);
        $this->makeClassTeacher($this->tenant, $this->sections['A'], $mentor['staff']);
        $principal = $this->staffMember($this->tenant, Role::Principal);
        $reason = ['reason' => 'Parent asked at the office in person'];

        $this->actingWithToken($vpPrimary['user'])->postJson($this->url, $reason)->assertForbidden();
        $this->actingWithToken($mentor['user'])->postJson($this->url, $reason)->assertForbidden();
        expect(collect($this->actingWithToken($mentor['user'])->getJson("/api/v1/students/{$this->studentId}")->assertOk()->json('data.guardians'))->first()['can_switch_on'])->toBeFalse();

        foreach ([$vpSenior['user'], $principal['user'], $this->chief] as $who) {
            $this->actingWithToken($who)->postJson($this->url, $reason)->assertCreated();
            $this->actingWithToken($this->clerk['user'])->deleteJson($this->url)->assertOk();
        }
    });

    it('switches one on even while the school makes none automatically', function () {
        plSetAutomatic($this, false);

        $this->actingWithToken($this->clerk['user'])->postJson($this->url, ['reason' => 'Requested by the Principal'])->assertCreated()->assertJsonPath('data.parent_login', true);
    });
});

it('keeps a guardian the office turned off switched off, until their phone changes', function () {
    $id = plAdmit($this, 'Aarav Patel', [['name' => 'Rakesh', 'phone' => '+919855550001']])->json('data.id');
    $guardian = $this->guardianOf($this->tenant, $this->inSchool($this->tenant, fn () => Student::query()->findOrFail($id)));

    $this->actingWithToken($this->clerk['user'])->deleteJson('/api/v1/guardians/'.$guardian->getKey().'/parent-login')->assertOk();
    expect(plUsersWithPhone($this, '+919855550001')[0]->status)->toBe('inactive');

    // A sibling admitted later with the same guardian does not bring it back, nor does the back-fill.
    plAdmit($this, 'Riya Patel', [['name' => 'Rakesh', 'phone' => '+919855550001']])->assertCreated();
    Artisan::call('people:parent-logins', ['code' => 'PLOG-BPL']);
    expect(plUsersWithPhone($this, '+919855550001')[0]->status)->toBe('inactive')
        ->and($this->guardianOf($this->tenant, $this->inSchool($this->tenant, fn () => Student::query()->findOrFail($id)))->user_id)->toBeNull();

    // A new phone gets a login; the login follows the phone.
    $this->actingWithToken($this->clerk['user'])->patchJson('/api/v1/guardians/'.$guardian->getKey(), ['phone' => '+919855550002'])
        ->assertOk()->assertJsonPath('data.parent_login', true)->assertJsonPath('data.parent_login_off', false);
    expect(plUsersWithPhone($this, '+919855550002'))->toHaveCount(1);
});

it('moves the login when a guardian\'s phone changes, and gives one when a phone is added later', function () {
    $id = plAdmit($this, 'Aarav Patel', [['name' => 'Rakesh', 'phone' => '+919866660001'], ['name' => 'No Phone Yet']])->json('data.id');
    $student = $this->inSchool($this->tenant, fn () => Student::query()->findOrFail($id));
    [$first, $second] = $this->inSchool($this->tenant, fn () => Guardian::query()->whereIn('_id', $student->guardian_ids)->orderBy('name')->get()->all());

    $this->actingWithToken($this->clerk['user'])->patchJson('/api/v1/guardians/'.$second->getKey(), ['phone' => '+919866660002'])
        ->assertOk()->assertJsonPath('data.parent_login', true);

    $this->actingWithToken($this->clerk['user'])->patchJson('/api/v1/guardians/'.$first->getKey(), ['phone' => '+919866660003'])
        ->assertOk()->assertJsonPath('data.parent_login', true);
    expect(plUsersWithPhone($this, '+919866660001')[0]->status)->toBe('inactive')
        ->and(plUsersWithPhone($this, '+919866660003')[0]->status)->toBe('active');
});

it('never wakes a former staff member\'s account as a parent login', function () {
    $former = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->inSchool($this->tenant, fn () => $former['user']->forceFill(['phone' => '+919877770001', 'status' => User::STATUS_INACTIVE])->save());

    plAdmit($this, 'Child Of Former Teacher', [['name' => 'Former Teacher', 'phone' => '+919877770001']])->assertCreated();

    $user = $this->freshUser($this->tenant, $former['user']);
    expect($user->status)->toBe('inactive')->and($user->roles)->toBe(['subject_teacher']);
});

it('makes parent logins for imported students too', function () {
    $headers = ['admission_no', 'name (required)', 'dob (required)', 'gender (required)', 'class (required)', 'section (required)', 'guardian_name (required)', 'guardian_phone (required)'];
    $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
    Spreadsheet::write($path, $headers, [
        ['', 'Imported One', '2014-01-01', 'female', '7', 'A', 'Parent One', '9888800001'],
        ['', 'Imported Two', '2014-01-02', 'male', '7', 'A', 'Parent One', '9888800001'],
    ]);
    $file = new UploadedFile($path, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $id = $this->actingWithToken($this->chief)->post('/api/v1/imports/students', ['file' => $file], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');
    $this->actingWithToken($this->chief)->postJson("/api/v1/imports/{$id}/commit")->assertStatus(202);

    $users = plUsersWithPhone($this, '+919888800001');
    expect($users)->toHaveCount(1)->and($users[0]->roles)->toBe(['parent']);
});

it('lets the school switch automatic parent logins off, and gives the missing ones when switched back on', function () {
    plSetAutomatic($this, false);
    plAdmit($this, 'While Off', [['name' => 'Parent', 'phone' => '+919899990001']])->assertCreated();
    expect(plUsersWithPhone($this, '+919899990001'))->toBe([]);

    plSetAutomatic($this, true);
    expect(plUsersWithPhone($this, '+919899990001'))->toHaveCount(1);
});

it('gives existing schools\' guardians their logins with people:parent-logins, once', function () {
    $this->enrol($this->tenant, $this->sections['A'], 'Old Student', '+919800000099');
    expect(plUsersWithPhone($this, '+919800000099'))->toBe([]);

    expect(Artisan::call('people:parent-logins', ['code' => 'PLOG-BPL']))->toBe(0);
    Artisan::call('people:parent-logins', ['code' => 'PLOG-BPL']);

    expect(plUsersWithPhone($this, '+919800000099'))->toHaveCount(1);
});
