<?php

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\Identity\Domain\Role;
use App\Modules\People\Domain\AdmissionNumbers;
use App\Modules\People\Domain\Import\Spreadsheet;
use App\Modules\People\Domain\StudentLogins;
use App\Modules\People\Models\AdmissionCounter;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Every admission number is automatic, in one fixed pattern:
| <school short code>/<academic year's start year>/<4-digit number>, the
| short code being the school code up to its first dash. Only the import of
| existing students may keep old numbers.
*/

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->school = $this->activeSchool('ADMNO-BPL-7K3', ['students' => 50]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->sections = $this->makeClass($this->tenant, '7', ['A']);
    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->clerk2 = $this->staffMember($this->tenant, Role::Clerk);
});

function admit(object $test, string $name, ?object $as = null, array $extra = []): TestResponse
{
    return $test->actingWithToken($as ?? $test->clerk['user'])->postJson('/api/v1/students', array_merge([
        'name' => $name,
        'dob' => '2014-05-21',
        'gender' => 'female',
        'section_id' => (string) $test->sections['A']->getKey(),
        'guardians' => [['name' => 'Parent of '.$name, 'phone' => '98'.str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT)]],
    ], $extra));
}

/** @param list<list<string>> $rows */
function importStudents(object $test, array $rows): array
{
    $headers = ['admission_no', 'name (required)', 'dob (required)', 'gender (required)', 'class (required)', 'section (required)', 'guardian_name (required)', 'guardian_phone (required)'];
    $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
    Spreadsheet::write($path, $headers, $rows);
    $file = new UploadedFile($path, 'students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $id = $test->actingWithToken($test->chief)->post('/api/v1/imports/students', ['file' => $file], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');

    return [$id, $test->actingWithToken($test->chief)->getJson("/api/v1/imports/{$id}")->assertOk()->json('data')];
}

it('takes the short code from the school code up to the first dash', function () {
    expect(AdmissionNumbers::shortCode('SPS-BPL-7K3'))->toBe('SPS')
        ->and(AdmissionNumbers::shortCode('SUNRISE-BPL'))->toBe('SUNRISE')
        ->and(AdmissionNumbers::shortCode('lakeview'))->toBe('LAKEVIEW')
        ->and(AdmissionNumbers::render('SPS', '2026', 413))->toBe('SPS/2026/0413')
        ->and(AdmissionNumbers::render('SPS', '2026', 12345))->toBe('SPS/2026/12345');
});

it('gives every admission the next number in the fixed pattern', function () {
    admit($this, 'First Child')->assertCreated()
        ->assertJsonPath('data.admission_no', 'ADMNO/2026/0001')
        ->assertJsonPath('data.admission_no_assigned', true);
    // A blank admission_no is the same as none.
    admit($this, 'Second Child', extra: ['admission_no' => ''])->assertCreated()->assertJsonPath('data.admission_no', 'ADMNO/2026/0002');
});

it('ignores any old admission_no_format setting, and no longer offers it', function () {
    expect($this->configBody($this->tenant)['policies'])->not->toHaveKey('people');

    // A config saved with the retired key still validates; the number stays in the fixed pattern.
    $principal = $this->staffMember($this->tenant, Role::Principal);
    $body = $this->configBody($this->tenant);
    $body['policies']['people'] = ['admission_no_format' => 'A-{year}-{seq:5}'];
    $this->inSchool($this->tenant, fn () => app(SchoolConfigService::class)->save($this->chief, $body, app(SchoolConfigService::class)->current()->version));
    $version = $this->inSchool($this->tenant, fn () => app(SchoolConfigService::class)->current()->version);
    $body['policies']['ptm']['remind_before_hours'] = 12;
    $this->actingWithToken($principal['user'], steppedUp: true)
        ->putJson('/api/v1/config', ['body' => $body, 'reason' => 'PTM reminders'], ['If-Match' => '"v'.$version.'"'])
        ->assertOk();

    admit($this, 'Format Child')->assertCreated()->assertJsonPath('data.admission_no', 'ADMNO/2026/0001');
});

it('restarts at 0001 for each academic year', function () {
    $numbers = $this->inSchool($this->tenant, function () {
        $service = app(AdmissionNumbers::class);
        $current = AcademicYear::current();
        $nextYear = (new AcademicYear)->forceFill(['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);

        return [$service->next($current), $service->next($current), $service->next($nextYear), $service->next($current), $service->next($nextYear),
            AdmissionCounter::query()->orderBy('key')->pluck('key')->all()];
    });

    expect($numbers)->toBe(['ADMNO/2026/0001', 'ADMNO/2026/0002', 'ADMNO/2027/0001', 'ADMNO/2026/0003', 'ADMNO/2027/0002', ['admission:2026', 'admission:2027']]);
});

it('gives two clerks different numbers', function () {
    $first = admit($this, 'Child One', $this->clerk['user'])->assertCreated()->json('data.admission_no');
    $second = admit($this, 'Child Two', $this->clerk2['user'])->assertCreated()->json('data.admission_no');
    $third = admit($this, 'Child Three', $this->clerk['user'])->assertCreated()->json('data.admission_no');

    expect([$first, $second, $third])->toBe(['ADMNO/2026/0001', 'ADMNO/2026/0002', 'ADMNO/2026/0003']);
});

it('takes each number once from the atomic counter, and gives back a number whose admission failed', function () {
    $numbers = $this->inSchool($this->tenant, function () {
        $year = AcademicYear::current();
        // Two requests at once each use their own service; the counter is the one shared document.
        $a = app()->make(AdmissionNumbers::class);
        $b = app()->make(AdmissionNumbers::class);
        $taken = [$a->next($year), $b->next($year), $a->next($year)];

        // Inside a failed transaction the increment rolls back with it.
        try {
            DB::connection('mongodb')->transaction(function () use ($b, $year, &$taken): void {
                $taken[] = 'rolled back: '.$b->next($year);

                throw new RuntimeException('admission failed');
            });
        } catch (RuntimeException) {
        }
        $taken[] = $a->next($year);

        return [$taken, AdmissionCounter::query()->count()];
    });

    expect($numbers[0])->toBe(['ADMNO/2026/0001', 'ADMNO/2026/0002', 'ADMNO/2026/0003', 'rolled back: ADMNO/2026/0004', 'ADMNO/2026/0004'])
        ->and($numbers[1])->toBe(1);
});

it('skips a number that is already taken, also in the recycle bin', function () {
    $this->enrol($this->tenant, $this->sections['A'], 'Old One', null, ['admission_no' => 'ADMNO/2026/0001']);
    $binned = $this->enrol($this->tenant, $this->sections['A'], 'Old Two', null, ['admission_no' => 'ADMNO/2026/0002']);
    $this->inSchool($this->tenant, fn () => $binned->delete());

    admit($this, 'New Child')->assertCreated()->assertJsonPath('data.admission_no', 'ADMNO/2026/0003');
});

it('refuses a typed admission number on the admission screen, and never changes one afterwards', function () {
    admit($this, 'Typed Child', extra: ['admission_no' => 'OLD-77'])
        ->assertStatus(422)->assertJsonPath('error.code', 'admission_no_automatic');
    admit($this, 'Array Child', extra: ['admission_no' => ['OLD-77']])
        ->assertStatus(422)->assertJsonPath('error.code', 'admission_no_automatic');
    expect($this->inSchool($this->tenant, fn () => Student::query()->count()))->toBe(0);

    $student = admit($this, 'Real Child')->assertCreated()->json('data');

    $this->actingWithToken($this->chief)->patchJson("/api/v1/students/{$student['id']}", ['admission_no' => 'NEW-1'])
        ->assertStatus(422)->assertJsonPath('error.code', 'admission_no_fixed');
    $this->actingWithToken($this->chief)->patchJson("/api/v1/students/{$student['id']}", ['admission_no' => null])
        ->assertStatus(422)->assertJsonPath('error.code', 'admission_no_fixed');
    // Sending it back unchanged (a whole form) is fine.
    $this->actingWithToken($this->chief)->patchJson("/api/v1/students/{$student['id']}", ['admission_no' => $student['admission_no'], 'name' => 'Real Child Renamed'])
        ->assertOk()->assertJsonPath('data.admission_no', 'ADMNO/2026/0001');
});

it('lets an import keep old numbers, checked for uniqueness (recycle bin and letter case too), and numbers blank rows', function () {
    $binned = $this->enrol($this->tenant, $this->sections['A'], 'Binned', null, ['admission_no' => 'BIN-1']);
    $this->inSchool($this->tenant, fn () => $binned->delete());

    [$id, $data] = importStudents($this, [
        ['', 'Row Two', '2014-01-01', 'female', '7', 'A', 'P2', '9811100002'],
        ['OLD/77', 'Row Three', '2014-01-02', 'male', '7', 'A', 'P3', '9811100003'],
        ['old/77', 'Row Four', '2014-01-03', 'female', '7', 'A', 'P4', '9811100004'],
        ['bin-1', 'Row Five', '2014-01-04', 'male', '7', 'A', 'P5', '9811100005'],
        ['///', 'Row Six', '2014-01-05', 'female', '7', 'A', 'P6', '9811100006'],
        // An old number that looks like the next automatic one: kept, and skipped by the counter.
        ['ADMNO/2026/0001', 'Row Seven', '2014-01-06', 'male', '7', 'A', 'P7', '9811100007'],
        ['', 'Row Eight', '2014-01-07', 'female', '7', 'A', 'P8', '9811100008'],
    ]);

    $rows = collect($data['rows'])->keyBy('row');
    expect($data['summary']['ok'])->toBe(4)
        ->and($rows[4]['messages'])->toBe(['admission_no old/77 is already used.'])
        ->and($rows[5]['messages'])->toBe(['admission_no bin-1 is already used.'])
        ->and($rows[6]['status'])->toBe('error')
        ->and($rows->pluck('admission_no_assigned', 'row')->filter()->all())->toBe([2 => true, 8 => true])
        ->and($this->inSchool($this->tenant, fn () => AdmissionCounter::query()->count()))->toBe(0);

    $this->actingWithToken($this->chief)->postJson("/api/v1/imports/{$id}/commit")->assertStatus(202);

    $numbers = $this->inSchool($this->tenant, fn () => Student::query()->get()->pluck('admission_no', 'name')->all());
    expect($numbers)->toMatchArray([
        'Row Two' => 'ADMNO/2026/0002',
        'Row Three' => 'OLD/77',
        'Row Seven' => 'ADMNO/2026/0001',
        'Row Eight' => 'ADMNO/2026/0003',
    ])->and($numbers)->not->toHaveKeys(['Row Four', 'Row Five', 'Row Six']);
});

it('makes a valid login name from any admission number', function () {
    expect(StudentLogins::loginName('SPS/2026/0413'))->toBe('sps20260413')
        ->and(StudentLogins::loginName('SUNRISE/2026/0001'))->toBe('sunrise20260001')
        ->and(StudentLogins::loginName('A-12'))->toBe('a12')
        // Not starting with a letter: an "s" in front, so it is never read as a phone number.
        ->and(StudentLogins::loginName('2015/000123'))->toBe('s2015000123')
        ->and(StudentLogins::loginName('---'))->toBe('student');
});

it('gives students login names from automatic and imported numbers, unique in the school, and they sign in with them', function () {
    $teacher = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->makeClassTeacher($this->tenant, $this->sections['A'], $teacher['staff']);
    $auto = admit($this, 'Auto Child')->assertCreated()->json('data');
    // Imported old numbers.
    $this->enrol($this->tenant, $this->sections['A'], 'Dash Child', null, ['admission_no' => 'A-12']);
    $this->enrol($this->tenant, $this->sections['A'], 'Plain Child', null, ['admission_no' => 'A12']);
    $this->enrol($this->tenant, $this->sections['A'], 'Digits Child', null, ['admission_no' => '2015/000123']);

    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['sign_in']['methods'][] = 'student_login';
        $configs->save($this->chief, $body, $configs->current()->version);
    });

    $sheet = collect($this->actingWithToken($teacher['user'])->postJson('/api/v1/sections/'.$this->sections['A']->getKey().'/student-setup-codes')
        ->assertCreated()->json('data.students'))->keyBy('name');

    expect($auto['admission_no'])->toBe('ADMNO/2026/0001')
        ->and($sheet['Auto Child']['login_name'])->toBe('admno20260001')
        ->and($sheet['Digits Child']['login_name'])->toBe('s2015000123')
        ->and([$sheet['Dash Child']['login_name'], $sheet['Plain Child']['login_name']])->toEqualCanonicalizing(['a12', 'a12_2']);

    app('auth')->forgetGuards();
    foreach (['Auto Child', 'Digits Child'] as $name) {
        $this->postJson('/api/v1/auth/password/set', ['school_code' => 'ADMNO-BPL-7K3', 'token' => $sheet[$name]['code'], 'password' => 'my-own-secret-77', 'password_confirmation' => 'my-own-secret-77'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['school_code' => 'ADMNO-BPL-7K3', 'login' => strtoupper($sheet[$name]['login_name']), 'password' => 'my-own-secret-77'])->assertOk();
        app('auth')->forgetGuards();
    }
});

it('skips a number kept in another letter case, so no two students share one', function () {
    // An import keeps an old number as typed.
    $this->enrol($this->tenant, $this->sections['A'], 'Old Lower', null, ['admission_no' => 'admno/2026/0001']);

    admit($this, 'New Child')->assertCreated()->assertJsonPath('data.admission_no', 'ADMNO/2026/0002');
});
