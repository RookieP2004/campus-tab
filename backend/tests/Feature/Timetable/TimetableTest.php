<?php

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\Communication\Models\Notification;
use App\Modules\Identity\Domain\Role;
use App\Modules\Leave\Domain\LeaveEffects;
use App\Modules\Leave\Http\Controllers\LeaveSetupController;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\Tenancy\Domain\DefaultConfig;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Modules\Timetable\Domain\TimetableSettings;
use App\Modules\Timetable\Models\Arrangement;
use App\Modules\Timetable\Models\Timetable;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Timetable and substitution. Dates: Tuesday 1 December 2026, 09:00 school
| time. The week runs Monday 30 November to Saturday 5 December; 3-4 Dec
| are Thursday and Friday.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('TT-BPL', ['modules' => ['attendance', 'leave', 'timetable']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->currentYear($this->tenant);
    $this->inSchool($this->tenant, fn () => LeaveSetupController::addStarterTypes());

    $seven = $this->makeClass($this->tenant, '7', ['A', 'B'], 'middle');
    $this->s7a = $seven['A'];
    $this->s7b = $seven['B'];
    $this->s3a = $this->makeClass($this->tenant, '3', ['A'], 'primary')['A'];

    $this->math = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');
    $this->sci = $this->makeSubject($this->tenant, 'SCI', 'Science');
    $this->eng = $this->makeSubject($this->tenant, 'ENG', 'English');
    $this->pe = $this->makeSubject($this->tenant, 'PE', 'Physical Education');

    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->vp = $this->staffMember($this->tenant, Role::VicePrincipal, ['wings' => ['primary']]);
    $this->anjali = namedStaff($this, Role::ClassTeacher, 'Anjali Verma');
    $this->rakesh = namedStaff($this, Role::SubjectTeacher, 'Rakesh Sharma');
    $this->pooja = namedStaff($this, Role::SubjectTeacher, 'Pooja Saxena');
    $this->deepak = namedStaff($this, Role::SubjectTeacher, 'Deepak Yadav');
    $this->kiran = namedStaff($this, Role::SubjectTeacher, 'Kiran Bose');
    $this->sunita = namedStaff($this, Role::SubjectTeacher, 'Sunita Rao');

    $this->makeClassTeacher($this->tenant, $this->s7b, $this->anjali['staff']);
    foreach ([[$this->s7b, $this->math, $this->anjali], [$this->s7a, $this->math, $this->anjali], [$this->s3a, $this->sci, $this->rakesh], [$this->s3a, $this->math, $this->pooja],
        [$this->s7b, $this->sci, $this->rakesh], [$this->s7a, $this->sci, $this->rakesh], [$this->s7b, $this->eng, $this->pooja],
        [$this->s7a, $this->eng, $this->sunita], [$this->s3a, $this->eng, $this->kiran], [$this->s7a, $this->pe, $this->deepak]] as [$section, $subject, $who]) {
        $this->assignTeacher($this->tenant, $section, $subject, $who['staff']);
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

function namedStaff(object $test, Role $role, string $name): array
{
    $made = $test->staffMember($test->tenant, $role, ['name' => $name]);
    $test->inSchool($test->tenant, fn () => $made['user']->forceFill(['name' => $name])->save());

    return $made;
}

function slot(int $day, int $period, object $subject, ?array $who, ?string $room = null): array
{
    return ['day' => $day, 'period' => $period, 'subject_id' => (string) $subject->getKey(), 'teacher_id' => $who === null ? null : (string) $who['staff']->getKey(), 'room' => $room];
}

/** Make a draft for the section and save these slots; returns the save response. */
function draftWith(object $test, array $who, object $section, array $slots, string $effective = '2026-12-01'): TestResponse
{
    $created = $test->actingWithToken($who['user'] ?? $who)->postJson('/api/v1/timetables', ['section_id' => (string) $section->getKey(), 'effective_from' => $effective]);
    $id = $created->json('data.id') ?? $created->json('error.details.id');
    $revision = $test->actingWithToken($who['user'] ?? $who)->getJson("/api/v1/timetables/{$id}")->json('data.revision');

    return $test->actingWithToken($who['user'] ?? $who)->withHeader('If-Match', '"r'.$revision.'"')->putJson("/api/v1/timetables/{$id}", ['slots' => $slots]);
}

function publishSection(object $test, object $section, array $slots, string $effective = '2026-12-01'): string
{
    $id = draftWith($test, $test->clerk, $section, $slots, $effective)->assertOk()->json('data.id');
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/timetables/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published');

    return $id;
}

/** 7-B's week: Maths with Anjali first period every day, Science second, English third. */
function sevenBWeek(object $test): array
{
    $slots = [];
    foreach ([1, 2, 3, 4, 5, 6] as $day) {
        $slots[] = slot($day, 1, $test->math, $test->anjali);
        $slots[] = slot($day, 2, $test->sci, $test->rakesh, $day === 2 ? 'Lab 1' : null);
        $slots[] = slot($day, 3, $test->eng, $test->pooja);
    }

    return $slots;
}

function approvedLeave(object $test, array $who, string $from, string $to): string
{
    $id = $test->actingWithToken($who['user'])->postJson('/api/v1/leave-requests', ['type_code' => 'CL', 'from' => $from, 'to' => $to, 'reason' => 'Family wedding in Indore'])->assertCreated()->json('data.id');
    $test->actingWithToken($test->clerk['user'])->postJson("/api/v1/leave-requests/{$id}/verify")->assertOk();
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/leave-requests/{$id}/approve")->assertOk();

    return $id;
}

it('builds 7-B\'s week: the Clerk drafts, the Principal publishes, the old version is kept', function () {
    $saved = draftWith($this, $this->clerk, $this->s7b, sevenBWeek($this))->assertOk()
        ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.periods', 18)->assertJsonPath('data.can.publish', false);
    $id = $saved->json('data.id');

    // The Clerk drafts but does not publish.
    $this->actingWithToken($this->clerk['user'])->postJson("/api/v1/timetables/{$id}/publish")->assertForbidden();
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/timetables/{$id}/publish", ['effective_from' => '2026-12-02'])->assertOk()
        ->assertJsonPath('data.status', 'published')->assertJsonPath('data.effective_from', '2026-12-02');

    // Published: no edits, no deleting.
    $this->actingWithToken($this->clerk['user'])->withHeader('If-Match', '"r2"')->putJson("/api/v1/timetables/{$id}", ['slots' => []])->assertStatus(409)->assertJsonPath('error.code', 'timetable_not_draft');
    $this->actingWithToken($this->clerk['user'])->deleteJson("/api/v1/timetables/{$id}")->assertStatus(409);

    // A second version from 7 December; the first stays as the record.
    $slots = sevenBWeek($this);
    $slots[0] = slot(1, 1, $this->eng, $this->pooja);
    $slots[2] = slot(1, 3, $this->math, $this->anjali);
    $v2 = draftWith($this, $this->clerk, $this->s7b, $slots, '2026-12-07')->assertOk()->assertJsonPath('data.version', 2)->json('data.id');
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/timetables/{$v2}/publish")->assertOk();

    $this->actingWithToken($this->principal['user'])->getJson('/api/v1/timetables?section_id='.$this->s7b->getKey())->assertOk()->assertJsonCount(2, 'data');
    $week1 = $this->actingWithToken($this->anjali['user'])->getJson('/api/v1/timetable/sections/'.$this->s7b->getKey().'/week?date=2026-12-02')->assertOk();
    expect($week1->json('data.days.0.version'))->toBeNull() // Monday 30 Nov: nothing in force yet
        ->and($week1->json('data.days.2.version'))->toBe(1)
        ->and($week1->json('data.days.2.periods.0.subject'))->toBe('Mathematics');
    $week2 = $this->actingWithToken($this->anjali['user'])->getJson('/api/v1/timetable/sections/'.$this->s7b->getKey().'/week?date=2026-12-07')->assertOk();
    expect($week2->json('data.days.0.version'))->toBe(2)->and($week2->json('data.days.0.periods.0.subject'))->toBe('English');
});

it('refuses a teacher in two places at once, also across wings with other bells', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));

    draftWith($this, $this->clerk, $this->s7a, [slot(1, 1, $this->math, $this->anjali)])->assertStatus(422)
        ->assertJsonPath('error.code', 'timetable_clash')->assertJsonPath('error.details.clashes.0.kind', 'teacher')
        ->assertJsonPath('error.details.clashes.0.other_section', '7-B');

    // The primary wing rings its own bells: its period 2 (08:30-09:10) overlaps 7-B's period 2 (08:40-09:20),
    // its period 1 (07:50-08:30) does not: the check goes by the clock, not the period number.
    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['timetable']['bells']['primary'] = [['period' => 1, 'starts' => '07:50', 'ends' => '08:30'], ['period' => 2, 'starts' => '08:30', 'ends' => '09:10']];
        $configs->save($this->chief, $body, $configs->current()->version);
    });
    draftWith($this, $this->vp, $this->s3a, [slot(1, 2, $this->sci, $this->rakesh)])->assertStatus(422)->assertJsonPath('error.code', 'timetable_clash');
    draftWith($this, $this->vp, $this->s3a, [slot(1, 1, $this->sci, $this->rakesh)])->assertOk();
});

it('refuses a room booked twice at once', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));

    draftWith($this, $this->clerk, $this->s7a, [slot(2, 2, $this->eng, $this->sunita, 'lab 1')])->assertStatus(422)
        ->assertJsonPath('error.details.clashes.0.kind', 'room')->assertJsonPath('error.details.clashes.0.room', 'lab 1');
    draftWith($this, $this->clerk, $this->s7a, [slot(2, 2, $this->eng, $this->sunita, 'Lab 2')])->assertOk();
});

it('refuses going over the daily or weekly load limit', function () {
    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['timetable']['max_periods_per_day'] = 2;
        $body['policies']['timetable']['max_periods_per_week'] = 3;
        $configs->save($this->chief, $body, $configs->current()->version);
    });

    draftWith($this, $this->clerk, $this->s7b, [slot(1, 1, $this->math, $this->anjali), slot(1, 4, $this->math, $this->anjali), slot(1, 5, $this->math, $this->anjali)])
        ->assertStatus(422)->assertJsonPath('error.code', 'teacher_overloaded')->assertJsonPath('error.details.per', 'day');
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 1, $this->math, $this->anjali), slot(2, 1, $this->math, $this->anjali), slot(3, 1, $this->math, $this->anjali), slot(4, 1, $this->math, $this->anjali)])
        ->assertStatus(422)->assertJsonPath('error.details.per', 'week');
});

it('checks the slots: school days, bells, one lesson a period, the teaching assignments', function () {
    draftWith($this, $this->clerk, $this->s7b, [slot(7, 1, $this->math, $this->anjali)])->assertStatus(422)->assertJsonPath('error.code', 'timetable_day_invalid');
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 9, $this->math, $this->anjali)])->assertStatus(422)->assertJsonPath('error.code', 'timetable_period_invalid');
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 1, $this->math, $this->anjali), slot(1, 1, $this->sci, $this->rakesh)])->assertStatus(422)->assertJsonPath('error.code', 'timetable_slot_twice');
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 1, $this->sci, $this->anjali)])->assertStatus(422)->assertJsonPath('error.code', 'teacher_not_assigned');
    // A free period may have no teacher.
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 6, $this->eng, null)])->assertOk();
    // Two people saving the same draft: the second gets a conflict.
    $id = $this->inSchool($this->tenant, fn () => (string) Timetable::query()->where('status', 'draft')->value('_id'));
    $this->actingWithToken($this->clerk['user'])->withHeader('If-Match', '"r1"')->putJson("/api/v1/timetables/{$id}", ['slots' => []])->assertStatus(409)->assertJsonPath('error.code', 'timetable_conflict');
    $this->flushHeaders();
    $this->actingWithToken($this->clerk['user'])->putJson("/api/v1/timetables/{$id}", ['slots' => []])->assertStatus(428);
    // Never in the past.
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/timetables/{$id}/publish", ['effective_from' => '2026-11-30'])->assertStatus(422)->assertJsonPath('error.code', 'effective_from_past');
});

it('lets a Vice Principal draft and publish only for their own wing', function () {
    $this->actingWithToken($this->vp['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $this->s7b->getKey()])->assertForbidden();
    $id = draftWith($this, $this->vp, $this->s3a, [slot(1, 1, $this->math, $this->pooja)])->assertOk()->json('data.id');
    $this->actingWithToken($this->vp['user'])->postJson("/api/v1/timetables/{$id}/publish")->assertOk();

    $sections = $this->actingWithToken($this->vp['user'])->getJson('/api/v1/timetable/sections')->assertOk()->json('data');
    expect(array_column($sections, 'label'))->toBe(['3-A']);
});

it('shows a section\'s week to its students and parents and its own timetable to a teacher', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));
    $aarav = $this->enrol($this->tenant, $this->s7b, 'Aarav Patel');
    $kabir = $this->enrol($this->tenant, $this->s7a, 'Kabir Shah');
    $parent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $aarav)));
    $other = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $kabir)));
    $student = $this->schoolUser($this->tenant, Role::Student, false);
    $this->inSchool($this->tenant, fn () => $aarav->forceFill(['user_id' => (string) $student->getKey()])->save());

    $url = '/api/v1/timetable/sections/'.$this->s7b->getKey().'/week?date=2026-12-02';
    $this->actingWithToken($parent)->getJson($url)->assertOk()->assertJsonPath('data.days.2.periods.0.teacher', 'Anjali Verma');
    $this->actingWithToken($student)->getJson($url)->assertOk();
    $this->actingWithToken($other)->getJson($url)->assertNotFound();
    // A subject teacher sees the sections they teach in (Rakesh: Science in 7-B), not others (Kiran teaches only 3-A).
    $this->actingWithToken($this->rakesh['user'])->getJson($url)->assertOk();
    expect(array_column($this->actingWithToken($this->kiran['user'])->getJson('/api/v1/timetable/sections')->json('data'), 'label'))->toBe(['3-A']);
    $this->actingWithToken($this->kiran['user'])->getJson($url)->assertNotFound();
    expect(array_column($this->actingWithToken($parent)->getJson('/api/v1/timetable/sections')->json('data'), 'label'))->toBe(['7-B']);

    $mine = $this->actingWithToken($this->rakesh['user'])->getJson('/api/v1/timetable/me?date=2026-12-02')->assertOk();
    expect($mine->json('data.days.0.periods'))->toBe([]) // Monday: not in force yet
        ->and($mine->json('data.days.1.periods'))->toHaveCount(1)
        ->and($mine->json('data.days.1.periods.0'))->toMatchArray(['kind' => 'lesson', 'section' => '7-B', 'subject' => 'Science', 'room' => 'Lab 1', 'starts' => '08:40']);
});

it('answers 403 module_disabled when the timetable module is not switched on', function () {
    $other = $this->activeSchool('OFF-BPL', ['modules' => ['attendance', 'leave']]);
    $principal = $this->staffMember($other['tenant'], Role::Principal);
    $this->actingWithToken($principal['user'])->getJson('/api/v1/timetable/sections')->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
    expect($this->actingWithToken($principal['user'])->getJson('/api/v1/me')->json('data.modules'))->not->toContain('timetable');
    expect($this->actingWithToken($this->principal['user'])->getJson('/api/v1/me')->json('data.modules'))->toContain('timetable');
});

it('lists the periods of approved leave and suggests free substitutes, same subject first, then the fewest this month', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));
    publishSection($this, $this->s7a, [slot(4, 1, $this->sci, $this->rakesh), slot(4, 2, $this->eng, $this->sunita)]);
    approvedLeave($this, $this->sunita, '2026-12-03', '2026-12-03');
    // Deepak already took one arrangement this month.
    $this->inSchool($this->tenant, fn () => Arrangement::create([
        'date' => '2026-12-02', 'month' => '2026-12', 'day' => 3, 'period' => 5, 'starts' => '10:55', 'ends' => '11:35', 'section_id' => (string) $this->s7a->getKey(), 'section_label' => '7-A',
        'wing' => 'middle', 'subject_id' => (string) $this->eng->getKey(), 'subject_name' => 'English', 'absent_teacher_id' => (string) $this->sunita['staff']->getKey(), 'absent_teacher_name' => 'Sunita Rao',
        'leave_request_id' => 'x', 'substitute_id' => (string) $this->deepak['staff']->getKey(), 'substitute_name' => 'Deepak Yadav', 'active' => true, 'assigned_by' => ['id' => 'x', 'name' => 'Clerk'],
    ]));

    $leave = approvedLeave($this, $this->anjali, '2026-12-03', '2026-12-04');
    $request = $this->actingWithToken($this->principal['user'])->getJson("/api/v1/leave-requests/{$leave}")->assertOk();
    $periods = array_values(array_filter($request->json('data.cover_needed'), fn ($r) => $r['kind'] === 'period'));
    expect($periods)->toHaveCount(2)->and($periods[0])->toMatchArray(['date' => '2026-12-03', 'period' => 1, 'section' => '7-B', 'subject' => 'Mathematics', 'starts' => '08:00']);

    $cover = $this->actingWithToken($this->clerk['user'])->getJson("/api/v1/timetable/cover?leave_request_id={$leave}")->assertOk();
    expect($cover->json('data'))->toHaveCount(2)->and($cover->json('data.0.arrangement'))->toBeNull();

    $q = http_build_query(['leave_request_id' => $leave, 'date' => '2026-12-03', 'period' => 1, 'section_id' => (string) $this->s7b->getKey()]);
    $names = array_column($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/timetable/cover/suggestions?{$q}")->assertOk()->json('data'), 'name');
    // Rakesh teaches 7-A then, Sunita is on leave, Anjali is the absent one.
    expect($names)->not->toContain('Rakesh Sharma')->not->toContain('Sunita Rao')->not->toContain('Anjali Verma')
        ->and($names[0])->toBe('Pooja Saxena') // teaches Mathematics in 3-A
        ->and(array_search('Kiran Bose', $names, true))->toBeLessThan(array_search('Deepak Yadav', $names, true));
});

it('assigns a substitute: refuses anyone on leave or busy, tells the substitute, shows it in their timetable and the report', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));
    publishSection($this, $this->s7a, [slot(4, 1, $this->sci, $this->rakesh)]);
    approvedLeave($this, $this->sunita, '2026-12-03', '2026-12-03');
    $leave = approvedLeave($this, $this->anjali, '2026-12-03', '2026-12-04');
    $body = ['leave_request_id' => $leave, 'date' => '2026-12-03', 'period' => 1, 'section_id' => (string) $this->s7b->getKey()];

    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->sunita['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'substitute_on_leave');
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->anjali['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'substitute_on_leave');
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->rakesh['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'substitute_busy');
    // A teacher cannot arrange cover; a Vice Principal only in their wing.
    $this->actingWithToken($this->pooja['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->deepak['staff']->getKey()])->assertForbidden();
    $this->actingWithToken($this->vp['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->deepak['staff']->getKey()])->assertForbidden();

    $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->deepak['staff']->getKey()])
        ->assertCreated()->assertJsonPath('data.substitute', 'Deepak Yadav')->json('data.id');
    $this->actingWithToken($this->principal['user'])->postJson('/api/v1/arrangements', $body + ['substitute_id' => (string) $this->kiran['staff']->getKey()])
        ->assertStatus(409)->assertJsonPath('error.code', 'cover_already_arranged');

    // The substitute hears, without names or details.
    $note = $this->inSchool($this->tenant, fn () => Notification::query()->where('user_id', (string) $this->deepak['user']->getKey())->where('type', 'timetable.arrangement')->firstOrFail());
    expect($note->title)->toBe('You have a new arrangement period')->and($note->title)->not->toContain('7-B')->not->toContain('Anjali');

    $mine = $this->actingWithToken($this->deepak['user'])->getJson('/api/v1/timetable/me?date=2026-12-03')->assertOk();
    expect($mine->json('data.days.3.periods.0'))->toMatchArray(['kind' => 'arrangement', 'section' => '7-B', 'subject' => 'Mathematics', 'absent_teacher' => 'Anjali Verma']);
    $this->actingWithToken($this->anjali['user'])->getJson('/api/v1/timetable/sections/'.$this->s7b->getKey().'/week?date=2026-12-03')->assertJsonPath('data.days.3.periods.0.substitute', 'Deepak Yadav');
    $this->actingWithToken($this->clerk['user'])->getJson("/api/v1/timetable/cover?leave_request_id={$leave}")->assertJsonPath('data.0.arrangement.substitute', 'Deepak Yadav');

    $report = $this->actingWithToken($this->principal['user'])->getJson('/api/v1/timetable/reports/arrangements?month=2026-12')->assertOk()->json('data.rows');
    expect(collect($report)->firstWhere('name', 'Deepak Yadav'))->toMatchArray(['taken' => 1, 'covered_for' => 0])
        ->and(collect($report)->firstWhere('name', 'Anjali Verma'))->toMatchArray(['taken' => 0, 'covered_for' => 1]);
    // A teacher sees only their own line.
    $own = $this->actingWithToken($this->deepak['user'])->getJson('/api/v1/timetable/reports/arrangements?month=2026-12')->assertOk();
    expect($own->json('data.rows'))->toHaveCount(1)->and($own->json('data.detail.0.role'))->toBe('took');

    // Cancelling the leave frees the substitute (the record stays, inactive).
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/leave-requests/{$leave}/cancel", ['remark' => 'Wedding postponed'])->assertOk();
    $this->inSchool($this->tenant, fn () => expect(Arrangement::query()->findOrFail($id)->active)->toBeFalse());
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('user_id', (string) $this->deepak['user']->getKey())->where('type', 'timetable.arrangement_removed')->count())->toBe(1));
});

it('in period mode lets a subject teacher mark only their own periods, and the substitute the one they cover', function () {
    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['attendance']['student_mode'] = 'period';
        $configs->save($this->chief, $body, $configs->current()->version);
    });
    publishSection($this, $this->s7b, sevenBWeek($this));
    $this->enrol($this->tenant, $this->s7b, 'Aarav Patel');
    $leave = approvedLeave($this, $this->anjali, '2026-12-03', '2026-12-03');
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', [
        'leave_request_id' => $leave, 'date' => '2026-12-03', 'period' => 1, 'section_id' => (string) $this->s7b->getKey(), 'substitute_id' => (string) $this->deepak['staff']->getKey(),
    ])->assertCreated();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
    $url = '/api/v1/attendance/sections/'.$this->s7b->getKey().'/days/2026-12-03';

    // Rakesh teaches Science in period 2, not Mathematics in period 1.
    $this->actingWithToken($this->rakesh['user'])->getJson($url.'?period=2')->assertOk()->assertJsonPath('data.rules.can_save', true)->assertJsonPath('data.lesson.subject', 'Science');
    $this->actingWithToken($this->rakesh['user'])->getJson($url.'?period=1')->assertOk()->assertJsonPath('data.rules.can_save', false);
    $this->actingWithToken($this->rakesh['user'])->putJson($url, ['period' => 1, 'statuses' => []])->assertForbidden();
    $this->actingWithToken($this->rakesh['user'])->putJson($url, ['period' => 2, 'statuses' => []])->assertOk();

    // Deepak covers period 1 for Anjali: he may open and mark it, and only it.
    $this->actingWithToken($this->deepak['user'])->getJson($url.'?period=1')->assertOk()->assertJsonPath('data.lesson.substitute', 'Deepak Yadav');
    $this->actingWithToken($this->deepak['user'])->putJson($url, ['period' => 1, 'statuses' => []])->assertOk();
    $this->actingWithToken($this->deepak['user'])->getJson($url.'?period=2')->assertNotFound();

    // The Excel template and upload of the covered period work for him too.
    $this->actingWithToken($this->deepak['user'])->get('/api/v1/attendance/sections/'.$this->s7b->getKey().'/template?date=2026-12-03&period=1')->assertOk();
    $csv = "roll_no,admission_no,name,status\n1,x,Aarav Patel,P\n";
    $this->actingWithToken($this->deepak['user'])->post($url.'/import', ['file' => UploadedFile::fake()->createWithContent('day.csv', $csv), 'period' => 1], ['Accept' => 'application/json'])->assertOk();
    $this->actingWithToken($this->deepak['user'])->post($url.'/import', ['file' => UploadedFile::fake()->createWithContent('day.csv', $csv), 'period' => 2], ['Accept' => 'application/json'])->assertNotFound();
});

it('never keeps last year\'s timetables in force', function () {
    // A 2025-26 timetable: Rakesh taught every Monday, period 1, in a section of that year.
    $this->inSchool($this->tenant, function () {
        $old = AcademicYear::create(['name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31']);
        Timetable::create([
            'year_id' => (string) $old->getKey(), 'section_id' => 'old7a', 'section_label' => '7-A', 'wing' => 'middle', 'status' => Timetable::PUBLISHED, 'version' => 1, 'effective_from' => '2025-06-01',
            'slots' => [['day' => 1, 'period' => 2, 'subject_id' => (string) $this->sci->getKey(), 'subject_name' => 'Science', 'teacher_id' => (string) $this->rakesh['staff']->getKey(), 'teacher_name' => 'Rakesh Sharma', 'room' => null]],
            'created_by' => ['id' => 'x', 'name' => 'Clerk'],
        ]);
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['timetable']['max_periods_per_day'] = 1;
        $configs->save($this->chief, $body, $configs->current()->version);
    });

    // Not in his week, not counted for his load, no clash with this year's 7-B.
    $this->actingWithToken($this->rakesh['user'])->getJson('/api/v1/timetable/me?date=2026-12-07')->assertOk()->assertJsonPath('data.days.0.periods', []);
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 2, $this->sci, $this->rakesh)])->assertOk();
});

it('checks the load on the dates other sections\' later timetables start', function () {
    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['timetable']['max_periods_per_day'] = 2;
        $configs->save($this->chief, $body, $configs->current()->version);
    });
    // From 10 December, 7-A gives Anjali two Monday periods.
    publishSection($this, $this->s7a, [slot(1, 2, $this->math, $this->anjali), slot(1, 3, $this->math, $this->anjali)], '2026-12-10');

    // A 7-B draft from 1 December with a third Monday period would put her over the limit from the 10th.
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 1, $this->math, $this->anjali)])->assertStatus(422)
        ->assertJsonPath('error.code', 'teacher_overloaded')->assertJsonPath('error.details.count', 3);
});

it('still lists the lessons of sections with no timetable yet when leave is approved', function () {
    $leave = approvedLeave($this, $this->anjali, '2026-12-03', '2026-12-03');
    $rows = $this->actingWithToken($this->principal['user'])->getJson("/api/v1/leave-requests/{$leave}")->assertOk()->json('data.cover_needed');

    $lessons = array_values(array_filter($rows, fn ($r) => $r['kind'] === 'lesson'));
    expect(array_column($lessons, 'section'))->toEqualCanonicalizing(['7-A', '7-B'])
        ->and(array_unique(array_column($lessons, 'subject')))->toBe(['Mathematics'])
        ->and(array_column($rows, 'kind'))->toContain('register');
});

it('tells a freed substitute only once the leave cancellation has committed', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));
    $leave = approvedLeave($this, $this->anjali, '2026-12-03', '2026-12-03');
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', [
        'leave_request_id' => $leave, 'date' => '2026-12-03', 'period' => 1, 'section_id' => (string) $this->s7b->getKey(), 'substitute_id' => (string) $this->deepak['staff']->getKey(),
    ])->assertCreated();

    // A cancellation whose transaction fails after freeing the substitute: nothing is sent, nothing changes.
    $this->inSchool($this->tenant, function () use ($leave) {
        $request = LeaveRequest::query()->findOrFail($leave);
        try {
            DB::connection('mongodb')->transaction(function () use ($request) {
                app(LeaveEffects::class)->revertStaff($request, ['2026-12-03']);
                throw new RuntimeException('the balance write failed');
            });
        } catch (RuntimeException) {
        }
        expect(Notification::query()->where('type', 'timetable.arrangement_removed')->count())->toBe(0)
            ->and(Arrangement::query()->where('leave_request_id', $leave)->value('active'))->toBeTrue();
    });

    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/leave-requests/{$leave}/cancel", ['remark' => 'Wedding postponed'])->assertOk();
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('type', 'timetable.arrangement_removed')->count())->toBe(1));
});

it('refuses a bell schedule with a period that ends before it starts or a repeated period', function (array $bells) {
    $this->inSchool($this->tenant, function () use ($bells) {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['timetable']['bells']['default'] = $bells;
        expect(fn () => $configs->save($this->chief, $body, $configs->current()->version))->toThrow(ApiException::class, 'period');
    });
})->with([
    'ends before it starts' => [[['period' => 1, 'starts' => '08:00', 'ends' => '08:40'], ['period' => 2, 'starts' => '10:55', 'ends' => '10:15']]],
    'the same period twice' => [[['period' => 1, 'starts' => '08:00', 'ends' => '08:40'], ['period' => 1, 'starts' => '08:40', 'ends' => '09:20']]],
]);

function saveBells(object $test, array $bells): void
{
    $test->inSchool($test->tenant, function () use ($test, $bells) {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['timetable']['bells'] = $bells;
        $configs->save($test->chief, $body, $configs->current()->version);
    });
}

it('refuses to take away a bell period a timetable still uses, and keeps period numbers when one is removed', function () {
    publishSection($this, $this->s7b, [slot(1, 8, $this->math, $this->anjali)]);
    $bells = DefaultConfig::bells();

    // Dropping period 3 keeps 4-8 as they are: 7-B's period 8 still has its bell.
    saveBells($this, ['default' => array_values(array_filter($bells, fn ($b) => $b['period'] !== 3))]);
    $this->actingWithToken($this->anjali['user'])->getJson('/api/v1/timetable/me?date=2026-12-07')->assertJsonPath('data.days.0.periods.0.starts', '13:25');

    // Dropping period 8, which 7-B uses, is refused.
    expect(fn () => saveBells($this, ['default' => array_values(array_filter($bells, fn ($b) => ! in_array($b['period'], [3, 8], true)))]))
        ->toThrow(ApiException::class, 'Period 8 is used by 7-B');
});

it('lets a wing with any name have its own bells', function () {
    saveBells($this, ['default' => DefaultConfig::bells(), 'Senior-Secondary' => [['period' => 1, 'starts' => '07:30', 'ends' => '08:10']]]);
    $this->inSchool($this->tenant, fn () => expect(app(TimetableSettings::class)->bellsFor('Senior-Secondary')[0]['starts'])->toBe('07:30'));
});

it('takes the school\'s timetable lock when publishing and a teacher\'s lock when arranging cover', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));
    $leave = approvedLeave($this, $this->anjali, '2026-12-03', '2026-12-03');
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', [
        'leave_request_id' => $leave, 'date' => '2026-12-03', 'period' => 1, 'section_id' => (string) $this->s7b->getKey(), 'substitute_id' => (string) $this->deepak['staff']->getKey(),
    ])->assertCreated();

    $locks = $this->inSchool($this->tenant, fn () => DB::connection('mongodb')->table('schedule_locks')->where('tenant_id', $this->tenant->id)->get()->pluck('n', 'key')->all());
    expect($locks['timetable'])->toBeGreaterThanOrEqual(2) // the save and the publish
        ->and($locks['teacher:'.$this->deepak['staff']->getKey()])->toBe(1);
});

it('starts a new draft from the latest published version, also one that starts later', function () {
    publishSection($this, $this->s7b, sevenBWeek($this));
    $slots = sevenBWeek($this);
    $slots[0] = slot(1, 1, $this->eng, $this->pooja);
    $slots[2] = slot(1, 3, $this->math, $this->anjali);
    publishSection($this, $this->s7b, $slots, '2026-12-14');

    $draft = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $this->s7b->getKey(), 'effective_from' => '2026-12-21'])->assertCreated();
    expect(collect($draft->json('data.slots'))->firstWhere(fn ($s) => $s['day'] === 1 && $s['period'] === 1)['subject_name'])->toBe('English');
});

it('does not clash with other sections\' versions that start after this section\'s own next version', function () {
    // 7-B's v1 is in force from 20 December.
    publishSection($this, $this->s7b, [slot(1, 2, $this->math, $this->anjali)], '2026-12-20');
    // From 5 January 7-A has Anjali on Mondays, period 1.
    publishSection($this, $this->s7a, [slot(1, 1, $this->math, $this->anjali)], '2027-01-05');

    // A 7-B draft for 1-19 December with Anjali in Monday period 1 never meets 7-A's January version.
    draftWith($this, $this->clerk, $this->s7b, [slot(1, 1, $this->math, $this->anjali)], '2026-12-01')->assertOk();
});

it('keeps one draft per section, also against a restore from the recycle bin', function () {
    $first = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $this->s7b->getKey()])->assertCreated()->json('data.id');
    $this->actingWithToken($this->clerk['user'])->deleteJson("/api/v1/timetables/{$first}")->assertOk();
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $this->s7b->getKey()])->assertCreated();

    $this->actingWithToken($this->chief, steppedUp: true)->postJson("/api/v1/recycle-bin/timetable/{$first}/restore")->assertStatus(409)->assertJsonPath('error.code', 'timetable_draft_exists');
    // Even written straight to the database, a second live draft is refused by the index.
    expect(fn () => $this->inSchool($this->tenant, fn () => Timetable::create([
        'year_id' => $this->s7b->year_id, 'section_id' => (string) $this->s7b->getKey(), 'section_label' => '7-B', 'status' => Timetable::DRAFT,
        'draft_key' => (string) $this->s7b->getKey(), 'version' => 9, 'slots' => [], 'created_by' => ['id' => 'x', 'name' => 'x'],
    ])))->toThrow(Exception::class);
});
