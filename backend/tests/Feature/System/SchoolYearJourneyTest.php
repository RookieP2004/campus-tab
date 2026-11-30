<?php

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Assessment\Models\Paper;
use App\Modules\Communication\Models\Notification;
use App\Modules\Fees\Jobs\SendFakeWebhook;
use App\Modules\Identity\Mail\PasswordLinkMail;
use App\Modules\Identity\Models\PlatformAdmin;
use App\Modules\Identity\Models\User;
use App\Modules\Licensing\Domain\LicenceKey;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\Reports\Models\ReportCard;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Sms\SmsSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;
use Tests\Concerns\TestData;

uses(RefreshMongoDatabase::class, CreatesSchools::class);

/*
| One school's whole first year, through the HTTP API, each step using what
| the one before made: the console sets up Lakeview Public School (Bhopal)
| with the code it makes (LPS-BPL-…) and a licence; the Chief activates it and sets up
| 2026-27; the Principal adds the teachers with their classes; the Clerk
| admits Aanya with a blank admission number, her parents' logins (one a
| teacher) are made at once and her fee dues follow; the timetable is drafted and published; attendance is taken
| by period in December (a missed period tells the parent, a half day holds
| fewer periods); Sunita's leave is approved and Deepak covers her lesson;
| the March marks are locked and Aanya's report card shows her period-based
| attendance; her parent pays online; the year-end promotion moves her up.
|
| Helpers from tests/Concerns are used only for sign-in mechanics: the
| console admin (made from the command line in real life) and bearer
| tokens for people who have already signed in once through the API.
*/

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function journeyAt(string $when): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($when, 'Asia/Kolkata'));
}

/** The next request from the console's browser, with its session cookie. */
function journeyConsole(object $test): object
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withHeaders(['Origin' => 'http://127.0.0.1:5174', 'Referer' => 'http://127.0.0.1:5174/'])
        ->withCredentials()->withCookie((string) config('session.cookie'), session()->getId());
}

/** Leaves the console's browser: no cookie, no origin, no token. */
function journeyLeaveConsole(object $test): void
{
    app('auth')->forgetGuards();
    $test->flushHeaders();
    (fn () => [$this->defaultCookies = [], $this->withCredentials = false])->call($test);
}

/** A request with no signed-in user (sign-in, public pages, webhooks). */
function journeyAnonymous(object $test): object
{
    app('auth')->forgetGuards();

    return $test->withoutToken();
}

/**
 * A new staff account's first sign-in, all through the API: the mailed
 * one-time link sets the password, then the person signs in, and when
 * MFA is required enrols it from the enrol-only token.
 */
function journeyFirstSignIn(object $test, string $schoolCode, string $email): User
{
    $mail = Mail::sent(PasswordLinkMail::class, fn (PasswordLinkMail $m) => $m->hasTo($email))->last();
    expect($mail)->not->toBeNull();
    parse_str((string) parse_url($mail->url, PHP_URL_QUERY), $query);

    journeyAnonymous($test)->postJson('/api/v1/auth/password/set', [
        'school_code' => $schoolCode, 'token' => $query['token'], 'password' => TestData::PASSWORD, 'password_confirmation' => TestData::PASSWORD,
    ])->assertOk();

    $login = journeyAnonymous($test)->postJson('/api/v1/auth/login', ['school_code' => $schoolCode, 'login' => $email, 'password' => TestData::PASSWORD])->assertOk();

    if ($login->json('data.mfa_enrolment_required') === true) {
        $limited = $login->json('data.token');
        $secret = journeyAnonymous($test)->withToken($limited)->postJson('/api/v1/me/mfa/enrol')->assertOk()->json('data.secret');
        app('auth')->forgetGuards();
        $test->withToken($limited)->postJson('/api/v1/me/mfa/enrol/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertOk()->assertJsonPath('data.session.token_abilities', ['*']);
    } else {
        expect($login->json('data.token'))->toBeString();
    }

    $tenant = Tenant::findByCode($schoolCode);

    return $test->inSchool($tenant, fn () => User::query()->where('email', $email)->firstOrFail());
}

/** The Principal adds a teacher with an account and, optionally, classes. */
function journeyAddTeacher(object $test, User $principal, string $name, string $role, array $allocation = [], ?string $phone = null): array
{
    $email = strtolower(str_replace(' ', '.', $name)).'@lakeview-bpl.test';
    $staff = $test->actingWithToken($principal)->postJson('/api/v1/staff', array_filter([
        'name' => $name, 'email' => $email, 'phone' => $phone, 'roles' => [$role], 'allocation' => $allocation ?: null,
    ]))->assertCreated()->assertJsonPath('data.status', 'active')->json('data');

    return ['staff_id' => $staff['id'], 'staff' => $staff, 'user' => journeyFirstSignIn($test, Tenant::query()->findOrFail($principal->tenant_id)->code, $email)];
}

function journeySlot(int $day, int $period, string $subjectId, ?array $who): array
{
    return ['day' => $day, 'period' => $period, 'subject_id' => $subjectId, 'teacher_id' => $who['staff_id'] ?? null, 'room' => null];
}

/** One period of 9-A saved by $who, Aanya's status given. */
function journeyMark(object $test, User $who, string $sectionId, string $studentId, string $date, int $period, string $status)
{
    return $test->actingWithToken($who)->putJson("/api/v1/attendance/sections/{$sectionId}/days/{$date}", ['period' => $period, 'statuses' => [$studentId => $status]]);
}

it('runs a school year from the console to the year-end promotion', function () {
    // ── 1. The console creates the school, with the code it makes, and its licence (16 March 2026) ──
    journeyAt('2026-03-16 10:00');
    $admin = PlatformAdmin::create(['name' => 'Ravi Platform', 'email' => 'ravi@campustab.test', 'password' => TestData::PASSWORD]);
    $admin->forceFill(['mfa' => ['enabled' => true], 'mfa_secret' => app(Google2FA::class)->generateSecretKey(32)])->save();
    $challenge = journeyConsole($this)->postJson('/api/v1/platform/auth/login', ['email' => 'ravi@campustab.test', 'password' => TestData::PASSWORD])->assertOk()->json('data.challenge');
    journeyConsole($this)->postJson('/api/v1/platform/auth/mfa/verify', [
        'challenge' => $challenge, 'code' => app(Google2FA::class)->getCurrentOtp((string) PlatformAdmin::query()->findOrFail($admin->getKey())->mfa_secret),
    ])->assertOk();

    $code = journeyConsole($this)->getJson('/api/v1/platform/schools/code-suggestion?'.http_build_query(['name' => 'Lakeview Public School', 'city' => 'Bhopal']))
        ->assertOk()->json('data.code');
    expect($code)->toMatch('/^LPS-BPL-['.LicenceKey::ALPHABET.']{3}$/');

    journeyConsole($this)->postJson('/api/v1/platform/schools', [
        'code' => $code, 'name' => 'Lakeview Public School', 'city' => 'Bhopal', 'email' => 'office@lakeview-bpl.test', 'phone' => '+919800000777',
    ])->assertCreated()->assertJsonPath('data.code', $code)->assertJsonPath('data.status', 'pending');

    $key = journeyConsole($this)->postJson("/api/v1/platform/schools/{$code}/licences", [
        'plan' => 'standard', 'modules' => config('licensing.modules'), 'students' => 200, 'staff' => 30, 'valid_to' => '2028-03-31',
    ])->assertCreated()->assertJsonPath('data.activation_needed', true)->json('data.key');
    // The console's Integrations page answers with every outside service's status, never a key.
    $services = journeyConsole($this)->getJson('/api/v1/platform/integrations')->assertOk()->json('data');
    expect(json_encode($services))->not->toContain('rzp_');
    journeyLeaveConsole($this);

    // ── 2. The Chief activates the school, then sets up 2026-27, Class 9-A and the subjects ──
    journeyAnonymous($this)->postJson('/api/v1/licences/activate/otp', ['key' => $key])->assertOk()->assertJsonPath('data.school.code', $code);
    preg_match('/\b(\d{6})\b/', (string) app(SmsSender::class)->lastTo('+919800000777'), $otp);
    $limited = journeyAnonymous($this)->postJson('/api/v1/licences/activate', [
        'key' => $key, 'otp' => $otp[1],
        'chief' => ['name' => 'Asha Verma', 'email' => 'asha.verma@lakeview-bpl.test', 'phone' => '+919812300001', 'password' => TestData::PASSWORD, 'password_confirmation' => TestData::PASSWORD],
    ])->assertCreated()->assertJsonPath('data.mfa_enrolment_required', true)->json('data.token');
    $secret = journeyAnonymous($this)->withToken($limited)->postJson('/api/v1/me/mfa/enrol')->assertOk()->json('data.secret');
    app('auth')->forgetGuards();
    $this->withToken($limited)->postJson('/api/v1/me/mfa/enrol/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();

    $tenant = Tenant::findByCode($code);
    expect($tenant->status)->toBe(Tenant::STATUS_ACTIVE);
    $chief = $this->inSchool($tenant, fn () => User::query()->where('email', 'asha.verma@lakeview-bpl.test')->firstOrFail());

    $yearId = $this->actingWithToken($chief)->postJson('/api/v1/academic-years', ['name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'make_current' => true])
        ->assertCreated()->json('data.id');
    $this->actingWithToken($chief)->postJson('/api/v1/classes', ['grade' => '9', 'name' => 'Class 9', 'sections' => ['A']])->assertCreated();
    // Class 10 too: the class 9 children move up into it next year.
    $this->actingWithToken($chief)->postJson('/api/v1/classes', ['grade' => '10', 'name' => 'Class 10', 'sections' => ['A']])->assertCreated();
    $classNine = collect($this->actingWithToken($chief)->getJson('/api/v1/classes')->assertOk()->json('data'))->firstWhere('grade', '9');
    $sectionId = collect($classNine['sections'])->firstWhere('name', 'A')['id'];
    $subjects = [];
    foreach (['MATH' => 'Mathematics', 'SCI' => 'Science', 'ENG' => 'English', 'PE' => 'Physical Education'] as $subjectCode => $name) {
        $subjects[$subjectCode] = $this->actingWithToken($chief)->postJson('/api/v1/subjects', ['code' => $subjectCode, 'name' => $name])->assertCreated()->json('data.id');
    }

    // The Chief adds the Principal and the Clerk; each signs in for the first time through the mailed link.
    foreach (['principal' => 'Kavita Sharma', 'clerk' => 'Ramesh Gupta'] as $role => $name) {
        $this->actingWithToken($chief)->postJson('/api/v1/staff', ['name' => $name, 'email' => "{$role}@lakeview-bpl.test", 'roles' => $role === 'clerk' ? ['clerk', 'staff_affairs'] : [$role]])
            ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.account.status', 'invited');
    }
    $principal = journeyFirstSignIn($this, $code, 'principal@lakeview-bpl.test');
    $clerk = journeyFirstSignIn($this, $code, 'clerk@lakeview-bpl.test');
    expect($principal->mfaEnabled())->toBeTrue()->and($clerk->mfaEnabled())->toBeTrue();

    // ── 3. The Principal adds the teachers with their classes (1 April 2026) ──
    journeyAt('2026-04-01 10:00');
    $rakesh = journeyAddTeacher($this, $principal, 'Rakesh Sharma', 'subject_teacher', ['teaching' => [['section_id' => $sectionId, 'subject_id' => $subjects['MATH']]]]);
    expect($rakesh['staff']['teaches'])->toHaveCount(1);
    // Pooja is also Aanya's mother (step 4).
    $pooja = journeyAddTeacher($this, $principal, 'Pooja Saxena', 'subject_teacher', ['teaching' => [['section_id' => $sectionId, 'subject_id' => $subjects['SCI']]]], '+919811130002');
    $sunita = journeyAddTeacher($this, $principal, 'Sunita Rao', 'subject_teacher', ['teaching' => [['section_id' => $sectionId, 'subject_id' => $subjects['ENG']]]]);
    $meena = journeyAddTeacher($this, $principal, 'Meena Joshi', 'class_teacher', ['class_mentor_section_id' => $sectionId, 'teaching' => []]);
    expect($meena['staff']['class_teacher_of'])->toBe(['9-A']);
    // Deepak teaches PE, which has no fixed period this term: he is free to cover. The Principal adds him
    // without classes; Ramesh (Clerk, with the Staff Affairs duty) gives him PE, and Deepak is told.
    $deepak = journeyAddTeacher($this, $principal, 'Deepak Yadav', 'subject_teacher');
    $this->actingWithToken($clerk)->putJson("/api/v1/staff/{$deepak['staff_id']}/allocation", ['allocation' => ['class_mentor_section_id' => null, 'teaching' => [['section_id' => $sectionId, 'subject_id' => $subjects['PE']]]]])
        ->assertOk();
    $this->inSchool($tenant, fn () => expect(Notification::query()->where('user_id', (string) $deepak['user']->getKey())->where('type', 'academic.allocation')->exists())->toBeTrue());
    // He may never allocate to himself.
    $clerkStaffId = $this->inSchool($tenant, fn () => (string) Staff::query()->where('user_id', (string) $clerk->getKey())->firstOrFail()->getKey());
    $this->actingWithToken($clerk)->putJson("/api/v1/staff/{$clerkStaffId}/allocation", ['allocation' => ['class_mentor_section_id' => null, 'teaching' => [['section_id' => $sectionId, 'subject_id' => $subjects['PE']]]]])
        ->assertForbidden()->assertJsonPath('error.code', 'allocation_self');
    $this->actingWithToken($principal)->getJson('/api/v1/teaching-assignments?section_id='.$sectionId)->assertOk()->assertJsonCount(4, 'data');

    // An elective: Farah teaches Computer Science in 9-A, which only the students who choose it take.
    $subjects['CS'] = $this->actingWithToken($chief)->postJson('/api/v1/subjects', ['code' => 'CS', 'name' => 'Computer Science', 'elective' => true])->assertCreated()->json('data.id');
    $farah = journeyAddTeacher($this, $principal, 'Farah Khan', 'subject_teacher', ['teaching' => [['section_id' => $sectionId, 'subject_id' => $subjects['CS']]]]);

    // ── 4. The Clerk sets up the fees, admits Aanya with a blank number, and her parents' logins and dues follow ──
    journeyAt('2026-04-02 10:00');
    $tuition = $this->actingWithToken($clerk)->postJson('/api/v1/fees/heads', ['name' => 'Tuition'])->assertCreated()->json('data.id');
    $this->actingWithToken($clerk)->postJson('/api/v1/fees/plans', [
        'name' => 'Class 9 regular', 'grades' => ['9'],
        'instalments' => [
            ['label' => 'Term 1', 'due_on' => '2026-04-10', 'lines' => [['head_id' => $tuition, 'amount' => '4500']]],
            ['label' => 'Term 2', 'due_on' => '2026-10-10', 'lines' => [['head_id' => $tuition, 'amount' => '4500']]],
        ],
    ])->assertCreated();

    $aanya = $this->actingWithToken($clerk)->postJson('/api/v1/students', [
        'name' => 'Aanya Verma', 'dob' => '2011-07-14', 'gender' => 'female', 'section_id' => $sectionId,
        'guardians' => [['name' => 'Sanjay Verma', 'relation' => 'father', 'phone' => '9811130001'], ['name' => 'Pooja Saxena', 'relation' => 'mother', 'phone' => '9811130002']],
    ])->assertCreated()
        ->assertJsonPath('data.admission_no', explode('-', $code)[0].'/2026/0001')
        ->assertJsonPath('data.admission_no_assigned', true)
        ->assertJsonPath('data.section_label', '9-A')
        ->json('data');
    $studentId = $aanya['id'];

    // Both guardians got a parent login at admission, with no step by the Clerk and no message sent;
    // Pooja, a teacher, keeps her one account and gains the Parent role.
    expect(array_column($aanya['guardians'], 'parent_login'))->toBe([true, true])
        ->and(app(SmsSender::class)->lastTo('+919811130001'))->toBeNull()
        ->and($this->inSchool($tenant, fn () => User::query()->where('phone', '+919811130002')->get()->pluck('roles')->all()))->toBe([['subject_teacher', 'parent']]);
    // The parent signs in with the SMS code and sees Aanya.
    journeyAnonymous($this)->postJson('/api/v1/auth/otp/request', ['school_code' => $code, 'phone' => '+919811130001'])->assertStatus(202);
    preg_match('/(\d{6})/', (string) app(SmsSender::class)->lastTo('+919811130001'), $sms);
    $parentToken = journeyAnonymous($this)->postJson('/api/v1/auth/otp/verify', ['school_code' => $code, 'phone' => '+919811130001', 'code' => $sms[1]])->assertOk()->json('data.token');
    app('auth')->forgetGuards();
    $this->withToken($parentToken)->getJson('/api/v1/students')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.admission_no', explode('-', $code)[0].'/2026/0001');
    $parent = $this->inSchool($tenant, fn () => User::query()->where('phone', '+919811130001')->firstOrFail());
    expect($parent->roles)->toBe(['parent']);

    // The term 1 due is raised now; term 2 waits until it is near.
    $this->actingWithToken($clerk)->postJson('/api/v1/fees/demands/raise')->assertOk()->assertJsonPath('data.raised', 1);
    $dues = $this->actingWithToken($parent)->getJson("/api/v1/students/{$studentId}/fees")->assertOk()->json('data');
    expect($dues['demands'])->toHaveCount(1)
        ->and($dues['demands'][0])->toMatchArray(['label' => 'Term 1', 'total_paise' => 450000, 'status' => 'due'])
        ->and(collect($dues['upcoming'])->pluck('label')->all())->toBe(['Term 2']);

    // Farah sees only students taking Computer Science: none yet, and Aanya's record stays closed even by her id.
    $this->actingWithToken($farah['user'])->getJson('/api/v1/students')->assertOk()->assertJsonCount(0, 'data');
    expect($this->actingWithToken($farah['user'])->getJson("/api/v1/students/{$studentId}")->status())->toBeIn([403, 404]);
    $this->actingWithToken($rakesh['user'])->getJson('/api/v1/students')->assertOk()->assertJsonCount(1, 'data');
    // Meena, 9-A's Class Mentor, records Aanya's choice; now Farah sees her, and a subject teacher can't change it.
    $this->actingWithToken($farah['user'])->putJson("/api/v1/students/{$studentId}/electives", ['subject_ids' => [$subjects['CS']]])->assertForbidden();
    $this->actingWithToken($meena['user'])->putJson("/api/v1/students/{$studentId}/electives", ['subject_ids' => [$subjects['CS']]])->assertOk();
    $this->actingWithToken($farah['user'])->getJson('/api/v1/students')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $studentId);

    // ── 5. The Clerk drafts 9-A's timetable, the Principal publishes it (3 April 2026) ──
    journeyAt('2026-04-03 10:00');
    // Monday to Saturday: 1 Maths (Rakesh), 2 Science (Pooja), 3 a period with no teacher, 4 English (Sunita).
    $slots = [];
    foreach ([1, 2, 3, 4, 5, 6] as $day) {
        array_push($slots, journeySlot($day, 1, $subjects['MATH'], $rakesh), journeySlot($day, 2, $subjects['SCI'], $pooja),
            journeySlot($day, 3, $subjects['MATH'], null), journeySlot($day, 4, $subjects['ENG'], $sunita));
    }
    $timetable = $this->actingWithToken($clerk)->postJson('/api/v1/timetables', ['section_id' => $sectionId, 'effective_from' => '2026-04-06'])->assertCreated()->json('data.id');
    $revision = $this->actingWithToken($clerk)->getJson("/api/v1/timetables/{$timetable}")->assertOk()->json('data.revision');
    $this->actingWithToken($clerk)->withHeader('If-Match', '"r'.$revision.'"')->putJson("/api/v1/timetables/{$timetable}", ['slots' => $slots])
        ->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.periods', 24);
    $this->actingWithToken($clerk)->postJson("/api/v1/timetables/{$timetable}/publish")->assertForbidden();
    $this->actingWithToken($principal)->postJson("/api/v1/timetables/{$timetable}/publish")->assertOk()->assertJsonPath('data.status', 'published');
    $this->actingWithToken($rakesh['user'])->getJson("/api/v1/timetable/sections/{$sectionId}/week?date=2026-12-03")->assertOk()
        ->assertJsonPath('data.days.3.periods.0.subject', 'Mathematics');

    // ── 6. Attendance by period, Thursday 3 December 2026 ──
    journeyAt('2026-12-03 11:00');
    $day = "/api/v1/attendance/sections/{$sectionId}/days/2026-12-03";
    $this->actingWithToken($meena['user'])->getJson($day.'?period=1')->assertOk()
        ->assertJsonPath('data.mode', 'period')->assertJsonPath('data.codes', ['P', 'A', 'L'])->assertJsonPath('data.periods_held', 8);

    // Each subject teacher marks their own period; Aanya misses Science.
    journeyMark($this, $rakesh['user'], $sectionId, $studentId, '2026-12-03', 1, 'P')->assertOk();
    journeyMark($this, $pooja['user'], $sectionId, $studentId, '2026-12-03', 1, 'P')->assertForbidden();
    journeyMark($this, $pooja['user'], $sectionId, $studentId, '2026-12-03', 2, 'A')->assertOk();
    // Period 3 has no teacher: the Class Mentor marks it (and only it).
    $this->actingWithToken($meena['user'])->getJson($day.'?period=3')->assertOk()->assertJsonPath('data.rules.can_save', true);
    journeyMark($this, $meena['user'], $sectionId, $studentId, '2026-12-03', 4, 'P')->assertForbidden()->assertJsonPath('error.code', 'period_has_teacher');
    journeyMark($this, $meena['user'], $sectionId, $studentId, '2026-12-03', 3, 'P')->assertOk();
    journeyMark($this, $sunita['user'], $sectionId, $studentId, '2026-12-03', 4, 'P')->assertOk();

    // The parent hears about the missed period, by number and subject, once.
    $this->inSchool($tenant, fn () => expect(Notification::query()->where('user_id', (string) $parent->getKey())->pluck('title')->all())
        ->toBe(['Aanya Verma missed period 2 (Science) today (3 December)']));

    // ── 7. Thursday afternoon: Sunita's leave for Friday 4 December is applied, verified, approved, and Deepak covers her lesson ──
    journeyAt('2026-12-03 14:00');
    // The Principal adds the starter leave types first (CL, EL, ...).
    $this->actingWithToken($principal)->postJson('/api/v1/leave-types/starter')->assertSuccessful();
    $leave = $this->actingWithToken($sunita['user'])->postJson('/api/v1/leave-requests', ['type_code' => 'CL', 'from' => '2026-12-04', 'to' => '2026-12-04', 'reason' => 'Family wedding in Indore'])
        ->assertCreated()->json('data.id');
    $this->actingWithToken($clerk)->postJson("/api/v1/leave-requests/{$leave}/verify")->assertOk();
    $this->actingWithToken($principal)->postJson("/api/v1/leave-requests/{$leave}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

    $cover = $this->actingWithToken($clerk)->getJson("/api/v1/timetable/cover?leave_request_id={$leave}")->assertOk()->json('data');
    expect($cover)->toHaveCount(1)->and($cover[0])->toMatchArray(['date' => '2026-12-04', 'period' => 4, 'arrangement' => null]);
    $this->actingWithToken($clerk)->postJson('/api/v1/arrangements', [
        'leave_request_id' => $leave, 'date' => '2026-12-04', 'period' => 4, 'section_id' => $sectionId, 'substitute_id' => $deepak['staff_id'],
    ])->assertCreated()->assertJsonPath('data.substitute', 'Deepak Yadav');

    // Saturday 5 December is a half day of two periods: the Clerk proposes it, the Principal approves.
    $halfDay = $this->actingWithToken($clerk)->postJson('/api/v1/calendar', ['date' => '2026-12-05', 'type' => 'half_day', 'title' => 'Sports day', 'periods' => 2])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->actingWithToken($principal)->postJson("/api/v1/calendar/{$halfDay}/approve")->assertOk()->assertJsonPath('data.periods', 2);

    // Friday: Deepak marks the period he covers; Sunita, on leave, may not.
    journeyAt('2026-12-04 11:00');
    journeyMark($this, $rakesh['user'], $sectionId, $studentId, '2026-12-04', 1, 'P')->assertOk();
    journeyMark($this, $pooja['user'], $sectionId, $studentId, '2026-12-04', 2, 'P')->assertOk();
    journeyMark($this, $meena['user'], $sectionId, $studentId, '2026-12-04', 3, 'P')->assertOk();
    journeyMark($this, $sunita['user'], $sectionId, $studentId, '2026-12-04', 4, 'P')->assertForbidden();
    $this->actingWithToken($deepak['user'])->getJson("/api/v1/attendance/sections/{$sectionId}/days/2026-12-04?period=4")->assertOk()
        ->assertJsonPath('data.lesson.substitute', 'Deepak Yadav');
    journeyMark($this, $deepak['user'], $sectionId, $studentId, '2026-12-04', 4, 'P')->assertOk();

    // Saturday: only the half day's two periods are held.
    journeyAt('2026-12-05 10:00');
    $this->actingWithToken($meena['user'])->getJson("/api/v1/attendance/sections/{$sectionId}/days/2026-12-05?period=1")->assertOk()
        ->assertJsonPath('data.half_day.periods', 2)->assertJsonPath('data.periods_held', 2);
    journeyMark($this, $rakesh['user'], $sectionId, $studentId, '2026-12-05', 1, 'P')->assertOk();
    journeyMark($this, $pooja['user'], $sectionId, $studentId, '2026-12-05', 2, 'P')->assertOk();
    journeyMark($this, $meena['user'], $sectionId, $studentId, '2026-12-05', 3, 'P')->assertUnprocessable()->assertJsonPath('error.code', 'period_not_held');

    // Nine of ten periods held: 90%.
    $this->actingWithToken($parent)->getJson("/api/v1/attendance/students/{$studentId}?month=2026-12")->assertOk()
        ->assertJsonPath('data.periods', ['attended' => 9, 'held' => 10]);

    // ── 8. March 2027: the marks are entered and locked, and the report card shows the period-based % ──
    journeyAt('2027-03-10 10:00');
    $scheme = $this->actingWithToken($principal)->postJson('/api/v1/assessment-schemes', ['name' => 'Class 9', 'grades' => ['9'], 'preset' => 'cbse_9_10'])->assertCreated()->json('data.id');
    $this->actingWithToken($principal)->putJson("/api/v1/assessment-schemes/{$scheme}", ['status' => 'active'])->assertOk();
    $this->actingWithToken($principal)->postJson('/api/v1/report-templates', ['name' => 'Secondary', 'grades' => ['9'], 'preset' => 'cbse_9_10'])->assertCreated();

    foreach (['internal' => [20, 16], 'board' => [80, 64]] as $component => [$max, $mark]) {
        $paper = $this->actingWithToken($clerk)->postJson('/api/v1/assessments', [
            'kind' => 'exam', 'type' => $component === 'internal' ? 'internal' : 'annual', 'name' => ucfirst($component), 'term' => 'Year', 'component' => $component,
            'from' => '2027-03-01', 'to' => '2027-03-05',
            'papers' => [['section_id' => $sectionId, 'subject_id' => $subjects['MATH'], 'max_marks' => $max]],
        ])->assertCreated()->json('data.papers.0.id');
        $this->actingWithToken($clerk)->postJson("/api/v1/papers/{$paper}/open")->assertOk();
        $version = $this->inSchool($tenant, fn () => Paper::query()->findOrFail($paper)->version);
        $this->actingWithToken($rakesh['user'])->withHeader('If-Match', '"v'.$version.'"')->putJson("/api/v1/papers/{$paper}/marks", ['marks' => [$studentId => ['value' => $mark]]])->assertOk();
        $this->actingWithToken($rakesh['user'])->postJson("/api/v1/papers/{$paper}/submit")->assertOk();
        $this->actingWithToken($meena['user'])->postJson("/api/v1/papers/{$paper}/verify")->assertOk();
        $this->actingWithToken($clerk)->postJson("/api/v1/papers/{$paper}/lock")->assertOk();
    }

    $this->actingWithToken($principal)->postJson("/api/v1/report-cards/sections/{$sectionId}/generate")->assertStatus(202);
    $cards = $this->actingWithToken($principal)->getJson("/api/v1/report-cards/sections/{$sectionId}")->assertOk()->json('data.cards');
    expect($cards)->toHaveCount(1);
    $card = $this->actingWithToken($principal)->getJson('/api/v1/report-cards/'.$cards[0]['id'])->assertOk()->json('data');
    expect($card['student']['id'])->toBe($studentId)
        ->and(collect($card['snapshot']['subjects'])->firstWhere('subject_id', $subjects['MATH'])['percent'])->toBe('80')
        ->and($card['attendance'])->toMatchArray(['mode' => 'period', 'percent' => 90.0, 'working' => 3]);
    $this->actingWithToken($principal)->postJson('/api/v1/report-cards/'.$cards[0]['id'].'/review')->assertOk();
    $run = $this->actingWithToken($principal)->postJson("/api/v1/report-cards/sections/{$sectionId}/publish")->assertStatus(202)->json('data.id');
    $this->actingWithToken($principal)->getJson("/api/v1/report-cards/runs/{$run}")->assertOk()->assertJsonPath('data.status', 'done');
    $this->actingWithToken($parent)->getJson("/api/v1/report-cards/students/{$studentId}")->assertOk()->assertJsonCount(1, 'data.cards');

    // ── 9. The parent pays both terms through the test gateway (12 March 2027) ──
    journeyAt('2027-03-12 10:00');
    $this->actingWithToken($chief)->putJson('/api/v1/fees/gateway', ['provider' => 'fake', 'key_id' => 'fake_key_001', 'key_secret' => 'fake-secret-abcdef', 'webhook_secret' => 'whsec-journey-123456'])->assertOk();
    // The nightly run has raised term 2 by now.
    $this->actingWithToken($clerk)->postJson('/api/v1/fees/demands/raise')->assertOk()->assertJsonPath('data.raised', 1);
    $dues = $this->actingWithToken($parent)->getJson("/api/v1/students/{$studentId}/fees")->assertOk()->json('data');
    expect($dues['balance_paise'])->toBe(900000)->and($dues['demands'])->toHaveCount(2);

    Queue::fake([SendFakeWebhook::class]);
    $order = $this->actingWithToken($parent)->postJson('/api/v1/fees/checkout', ['student_id' => $studentId, 'demand_ids' => array_column($dues['demands'], 'id')])
        ->assertCreated()->json('data');
    expect($order['amount_paise'])->toBe(900000)->and($order['fake'])->toBeTrue();
    $this->actingWithToken($parent)->postJson('/api/v1/fees/checkout/'.$order['id'].'/fake', ['outcome' => 'paid'])->assertStatus(202);
    $webhook = null;
    Queue::assertPushed(SendFakeWebhook::class, function (SendFakeWebhook $job) use (&$webhook) {
        $webhook = $job;

        return true;
    });
    journeyAnonymous($this)->call('POST', '/api/v1/webhooks/payments/fake', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $webhook->signature], $webhook->body)
        ->assertOk()->assertJsonPath('data.outcome', 'paid');

    $paid = $this->actingWithToken($parent)->getJson("/api/v1/students/{$studentId}/fees")->assertOk()->json('data');
    expect($paid['balance_paise'])->toBe(0)
        ->and(collect($paid['demands'])->pluck('status')->unique()->all())->toBe(['paid'])
        ->and($paid['receipts'])->toHaveCount(1)->and($paid['receipts'][0]['mode'])->toBe('online');

    // ── 10. Year-end promotion moves Aanya to Class 10 in 2027-28 (25 March 2027) ──
    journeyAt('2027-03-25 10:00');
    $to = ['name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31'];
    $preview = $this->actingWithToken($principal)->postJson('/api/v1/promotions/preview', ['to' => $to])->assertOk()->json('data');
    $row = collect(collect($preview['sections'])->firstWhere('section', '9-A')['students'])->firstWhere('id', $studentId);
    expect($row)->toMatchArray(['action' => 'promote', 'suggested' => 'promote', 'to_section' => '10-A'])
        ->and($preview['dues']['students'])->toBe([]);
    $this->actingWithToken($principal)->postJson('/api/v1/promotions/apply', ['to' => $to, 'exceptions' => [], 'digest' => $preview['digest']])
        ->assertOk()->assertJsonPath('data.to.name', '2027-28');

    $this->inSchool($tenant, function () use ($yearId, $studentId) {
        $old = AcademicYear::query()->findOrFail($yearId);
        $new = AcademicYear::query()->where('name', '2027-28')->firstOrFail();
        expect($old->status)->toBe('closed')->and($new->status)->toBe('current')->and(AcademicYear::current()?->getKey())->toEqual($new->getKey());
        $moved = Enrolment::query()->where('year_id', (string) $new->getKey())->where('student_id', $studentId)->firstOrFail();
        expect(Section::query()->findOrFail($moved->section_id)->label)->toBe('10-A');
        expect(ReportCard::query()->where('student_id', $studentId)->value('status'))->toBe(ReportCard::PUBLISHED);
    });
    $this->actingWithToken($parent)->getJson("/api/v1/students/{$studentId}")->assertOk()->assertJsonPath('data.section_label', '10-A');
});
