<?php

use App\Modules\Attendance\Domain\AttendanceTally;
use App\Modules\Attendance\Models\AttendanceDay;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Communication\Models\Notification;
use App\Modules\Identity\Domain\Role;
use App\Modules\Leave\Http\Controllers\LeaveSetupController;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\Reports\Domain\ResultBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Attendance by period (decision 0020). Thursday 3 December 2026, 09:00
| school time. 7-B's Thursday: 1 Maths (Rakesh), 2 Science (Pooja),
| 3 a free period with no teacher, 4 English (Sunita, on leave, no cover),
| 5 PE (Deepak, on leave, Kiran covers). Meena is 7-B's Class Mentor.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('PER-BPL', ['modules' => ['attendance', 'leave', 'timetable']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->currentYear($this->tenant);
    $this->inSchool($this->tenant, fn () => LeaveSetupController::addStarterTypes());

    $seven = $this->makeClass($this->tenant, '7', ['A', 'B'], 'middle');
    [$this->s7a, $this->s7b] = [$seven['A'], $seven['B']];
    $this->math = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');
    $this->sci = $this->makeSubject($this->tenant, 'SCI', 'Science');
    $this->eng = $this->makeSubject($this->tenant, 'ENG', 'English');
    $this->pe = $this->makeSubject($this->tenant, 'PE', 'Physical Education');

    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->meena = paStaff($this, Role::ClassTeacher, 'Meena Joshi');
    $this->rakesh = paStaff($this, Role::SubjectTeacher, 'Rakesh Sharma');
    $this->pooja = paStaff($this, Role::SubjectTeacher, 'Pooja Saxena');
    $this->sunita = paStaff($this, Role::SubjectTeacher, 'Sunita Rao');
    $this->deepak = paStaff($this, Role::SubjectTeacher, 'Deepak Yadav');
    $this->kiran = paStaff($this, Role::SubjectTeacher, 'Kiran Bose');

    $this->makeClassTeacher($this->tenant, $this->s7b, $this->meena['staff']);
    foreach ([[$this->s7b, $this->math, $this->rakesh], [$this->s7b, $this->sci, $this->pooja], [$this->s7b, $this->eng, $this->sunita], [$this->s7b, $this->pe, $this->deepak], [$this->s7a, $this->sci, $this->rakesh], [$this->s7a, $this->eng, $this->kiran]] as [$section, $subject, $who]) {
        $this->assignTeacher($this->tenant, $section, $subject, $who['staff']);
    }

    $this->aarav = $this->enrol($this->tenant, $this->s7b, 'Aarav Patel', '+919811120001');
    $this->riya = $this->enrol($this->tenant, $this->s7b, 'Riya Shah', '+919811120002');
    $this->aaravParent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->aarav)));
    $this->riyaParent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->riya)));
});

afterEach(fn () => CarbonImmutable::setTestNow());

function paStaff(object $test, Role $role, string $name): array
{
    $made = $test->staffMember($test->tenant, $role, ['name' => $name]);
    $test->inSchool($test->tenant, fn () => $made['user']->forceFill(['name' => $name])->save());

    return $made;
}

function paSlot(int $day, int $period, object $subject, ?array $who): array
{
    return ['day' => $day, 'period' => $period, 'subject_id' => (string) $subject->getKey(), 'teacher_id' => $who === null ? null : (string) $who['staff']->getKey(), 'room' => null];
}

/** Publishes 7-B's week (the same lessons Monday to Saturday) and sets up the leave and cover of 3 December. */
function paTimetable(object $test): void
{
    $slots = [];
    foreach ([1, 2, 3, 4, 5, 6] as $day) {
        array_push($slots, paSlot($day, 1, $test->math, $test->rakesh), paSlot($day, 2, $test->sci, $test->pooja), paSlot($day, 3, $test->math, null),
            paSlot($day, 4, $test->eng, $test->sunita), paSlot($day, 5, $test->pe, $test->deepak));
    }
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Kolkata'));
    $created = $test->actingWithToken($test->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $test->s7b->getKey(), 'effective_from' => '2026-12-01'])->assertCreated();
    $id = $created->json('data.id');
    $revision = $test->actingWithToken($test->clerk['user'])->getJson("/api/v1/timetables/{$id}")->json('data.revision');
    $test->actingWithToken($test->clerk['user'])->withHeader('If-Match', '"r'.$revision.'"')->putJson("/api/v1/timetables/{$id}", ['slots' => $slots])->assertOk();
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/timetables/{$id}/publish")->assertOk();

    paLeave($test, $test->sunita, '2026-12-03');
    $deepak = paLeave($test, $test->deepak, '2026-12-03');
    $test->actingWithToken($test->clerk['user'])->postJson('/api/v1/arrangements', [
        'leave_request_id' => $deepak, 'date' => '2026-12-03', 'period' => 5, 'section_id' => (string) $test->s7b->getKey(), 'substitute_id' => (string) $test->kiran['staff']->getKey(),
    ])->assertCreated();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
}

function paLeave(object $test, array $who, string $date): string
{
    $id = $test->actingWithToken($who['user'])->postJson('/api/v1/leave-requests', ['type_code' => 'CL', 'from' => $date, 'to' => $date, 'reason' => 'Family wedding in Indore'])->assertCreated()->json('data.id');
    $test->actingWithToken($test->clerk['user'])->postJson("/api/v1/leave-requests/{$id}/verify")->assertOk();
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/leave-requests/{$id}/approve")->assertOk();

    return $id;
}

function paUrl(object $test, string $date = '2026-12-03', $section = null): string
{
    return '/api/v1/attendance/sections/'.($section ?? $test->s7b)->getKey().'/days/'.$date;
}

/** Saves one period of 7-B: statuses by student name initial (a = Aarav, r = Riya). */
function paMark(object $test, array $who, int $period, array $statuses, string $date = '2026-12-03', ?string $reason = null)
{
    $body = ['period' => $period, 'statuses' => array_filter([
        (string) $test->aarav->getKey() => $statuses['a'] ?? null, (string) $test->riya->getKey() => $statuses['r'] ?? null,
    ])];
    if ($reason !== null) {
        $body['reason'] = $reason;
    }

    return $test->actingWithToken($who['user'])->putJson(paUrl($test, $date), $body);
}

function paHalfDay(object $test, string $date, ?int $periods = null): void
{
    $id = $test->actingWithToken($test->clerk['user'])->postJson('/api/v1/calendar', array_filter(['date' => $date, 'type' => 'half_day', 'title' => 'Sports day', 'periods' => $periods]))
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/calendar/{$id}/approve")->assertOk()->assertJsonPath('data.periods', $periods ?? 4);
}

it('takes attendance by period in a new school, with P, A and L only', function () {
    expect($this->configBody($this->tenant)['policies']['attendance'])->toMatchArray(['student_mode' => 'period', 'half_day_periods' => 4]);

    $this->actingWithToken($this->meena['user'])->getJson(paUrl($this).'?period=1')->assertOk()
        ->assertJsonPath('data.mode', 'period')->assertJsonPath('data.codes', ['P', 'A', 'L'])->assertJsonPath('data.periods_held', 8);
    paMark($this, $this->meena, 1, ['a' => 'HD'])->assertUnprocessable()->assertJsonPath('error.code', 'attendance_status_invalid');
    paMark($this, $this->meena, 1, ['a' => 'L'])->assertOk();
});

it('lets the subject teacher or substitute mark a period, the mentor only an uncovered one, and the office any', function () {
    paTimetable($this);

    // Period 1 is Rakesh's Maths: he marks it; Pooja and the mentor may not.
    paMark($this, $this->rakesh, 1, [])->assertOk();
    paMark($this, $this->pooja, 1, [])->assertForbidden();
    $this->actingWithToken($this->meena['user'])->getJson(paUrl($this).'?period=1')->assertOk()
        ->assertJsonPath('data.rules.can_save', false)->assertJsonPath('data.rules.refusal', 'period_has_teacher')->assertJsonPath('data.lesson.uncovered', false);
    paMark($this, $this->meena, 1, [])->assertForbidden()->assertJsonPath('error.code', 'period_has_teacher');

    // Period 3 has no teacher; period 4's teacher is on leave with no cover: the mentor marks both.
    $this->actingWithToken($this->meena['user'])->getJson(paUrl($this).'?period=4')->assertOk()->assertJsonPath('data.lesson.uncovered', true);
    paMark($this, $this->meena, 3, [])->assertOk();
    paMark($this, $this->meena, 4, [])->assertOk();
    paMark($this, $this->sunita, 4, [])->assertForbidden();

    // Period 5 is covered by Kiran: he marks it, the mentor and Deepak may not.
    paMark($this, $this->meena, 5, [])->assertForbidden();
    paMark($this, $this->kiran, 5, [])->assertOk();
    paMark($this, $this->kiran, 2, [])->assertNotFound();

    // The office marks any period.
    paMark($this, $this->clerk, 2, ['a' => 'A'])->assertOk();
    paMark($this, $this->principal, 6, [])->assertOk();

    $this->inSchool($this->tenant, fn () => expect(AttendanceDay::query()->where('section_id', (string) $this->s7b->getKey())->pluck('period')->sort()->values()->all())->toBe([1, 2, 3, 4, 5, 6]));
});

it('with no timetable lets subject teachers mark any period of a section they teach, and the mentor any period', function () {
    $url = paUrl($this, '2026-12-03', $this->s7a);
    $this->actingWithToken($this->rakesh['user'])->putJson($url, ['period' => 7, 'statuses' => []])->assertOk();
    $this->actingWithToken($this->pooja['user'])->putJson($url, ['period' => 7, 'statuses' => []])->assertNotFound();
    $this->actingWithToken($this->pooja['user'])->putJson(paUrl($this), ['period' => 7, 'statuses' => []])->assertOk();
    paMark($this, $this->meena, 2, [])->assertOk();
});

it('keeps each period\'s own edit window and lets its own marker enter it late from paper', function () {
    paTimetable($this);
    $p1 = $this->actingWithToken($this->rakesh['user'])->getJson(paUrl($this).'?period=1')->json('data.rules.window_closes_at');
    $p6 = $this->actingWithToken($this->principal['user'])->getJson(paUrl($this).'?period=6')->json('data.rules.window_closes_at');
    // Bells: period 1 at 08:00, period 6 at 12:05; the window is 4 hours.
    expect(CarbonImmutable::parse($p1)->setTimezone('Asia/Kolkata')->format('H:i'))->toBe('12:00')
        ->and(CarbonImmutable::parse($p6)->setTimezone('Asia/Kolkata')->format('H:i'))->toBe('16:05');

    // The next day: Rakesh enters 3 December's period 1 from the paper register; Pooja may not.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-04 10:00', 'Asia/Kolkata'));
    paMark($this, $this->rakesh, 1, [])->assertUnprocessable()->assertJsonPath('error.code', 'reason_required');
    paMark($this, $this->pooja, 1, [], '2026-12-03', 'Entered from the paper register')->assertForbidden();
    paMark($this, $this->rakesh, 1, ['a' => 'A'], '2026-12-03', 'No internet; entered from the paper register')->assertOk()
        ->assertJsonPath('data.late_entry.reason', 'No internet; entered from the paper register');

    // The Excel upload is per period too.
    $csv = "roll_no,admission_no,name,status\n1,{$this->riya->admission_no},Riya Shah,HD\n";
    $this->actingWithToken($this->pooja['user'])->post(paUrl($this).'/import', ['file' => UploadedFile::fake()->createWithContent('day.csv', $csv), 'period' => 2, 'reason' => 'From the paper register'], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.errors', 1)->assertJsonPath('data.rows.0.messages.0', 'status must be P, A, L.');
});

it('holds only the half day\'s periods', function () {
    paHalfDay($this, '2026-12-03');

    $this->actingWithToken($this->meena['user'])->getJson(paUrl($this).'?period=4')->assertOk()
        ->assertJsonPath('data.half_day.periods', 4)->assertJsonPath('data.periods_held', 4);
    paMark($this, $this->meena, 5, [])->assertUnprocessable()->assertJsonPath('error.code', 'period_not_held');
    paMark($this, $this->meena, 2, [])->assertOk();

    $row = collect($this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/summary?date=2026-12-03')->assertOk()->json('data.sections'))
        ->firstWhere('section', $this->s7b->label);
    expect($row['periods'])->toBe(['held' => 4, 'marked' => [2], 'unmarked' => [1, 3, 4]]);
});

it('works out the day and the year from periods attended over periods held', function () {
    paHalfDay($this, '2026-12-02', 2);
    // Wednesday, a half day of two periods: Aarav misses both, Riya attends both.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Kolkata'));
    paMark($this, $this->meena, 1, ['a' => 'A'], '2026-12-02');
    paMark($this, $this->meena, 2, ['a' => 'A'], '2026-12-02');
    // Thursday: four periods marked; Aarav P, A, L, P (3 of 4); Riya on leave in period 4.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 15:00', 'Asia/Kolkata'));
    foreach ([1 => 'P', 2 => 'A', 3 => 'L'] as $period => $status) {
        paMark($this, $this->meena, $period, ['a' => $status])->assertOk();
    }
    paMark($this, $this->meena, 4, [])->assertOk();
    $this->inSchool($this->tenant, function () {
        $day = AttendanceDay::query()->where('date', '2026-12-03')->where('period', 4)->firstOrFail();
        $day->forceFill(['entries' => array_map(fn ($e) => $e['student_id'] === (string) $this->riya->getKey() ? ['student_id' => $e['student_id'], 'status' => 'LV'] : $e, $day->entries)])->save();
    });

    // Today's summary: 7 of 8 student-periods attended.
    $row = collect($this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/summary?date=2026-12-03')->json('data.sections'))->firstWhere('section', $this->s7b->label);
    expect($row)->toMatchArray(['marked' => true, 'percent' => 85.7, 'partial' => 1])
        ->and($row['periods']['unmarked'])->toBe([5, 6, 7, 8])
        ->and($row['counts'])->toMatchArray(['P' => 1, 'A' => 0, 'L' => 1]);

    // The monthly register: P for all periods, A for none, otherwise the day's %.
    $register = collect($this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/register?section_id='.$this->s7b->getKey().'&month=2026-12')->assertOk()->json('data.students'))->keyBy('name');
    expect($register['Aarav Patel']['marks']['2026-12-02'])->toBe('A')
        ->and($register['Aarav Patel']['marks']['2026-12-03'])->toEqual(75)
        ->and($register['Riya Shah']['marks']['2026-12-03'])->toBe('P')
        ->and($register['Aarav Patel']['percent'])->toEqual(50)   // 3 of 6
        ->and($register['Riya Shah']['percent'])->toEqual(100);   // 5 of 5: the leave period is not held

    // The parent's view: the days with their periods, and the year's %.
    $mine = $this->actingWithToken($this->aaravParent)->getJson('/api/v1/attendance/students/'.$this->aarav->getKey().'?month=2026-12')->assertOk()->json('data');
    expect($mine['percent'])->toEqual(50)->and($mine['periods'])->toEqual(['attended' => 3, 'held' => 6])
        ->and($mine['days'][1])->toMatchArray(['date' => '2026-12-03', 'status' => null, 'percent' => 75.0])
        ->and(collect($mine['days'][1]['periods'])->pluck('status')->all())->toBe(['P', 'A', 'L', 'P']);

    // Below the 75% threshold: Aarav only.
    $below = $this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/below-threshold')->assertOk()->json('data.students');
    expect(collect($below)->pluck('name')->all())->toBe(['Aarav Patel'])->and($below[0]['days'])->toBe(2);

    // The report card: the period-based % over the working days.
    $card = $this->inSchool($this->tenant, fn () => app(ResultBuilder::class)->attendance($this->s7b));
    expect($card[(string) $this->aarav->getKey()])->toMatchArray(['mode' => 'period', 'percent' => 50.0, 'working' => 2, 'periods_held' => 6.0]);
});

it('tells the parent once per run of missed periods, naming the period and subject, never twice', function () {
    paTimetable($this);
    // Riya is absent from period 1 on; Aarav attends period 1 and misses 2 and 3, then comes back.
    paMark($this, $this->rakesh, 1, ['r' => 'A'])->assertOk();
    paMark($this, $this->pooja, 2, ['a' => 'A', 'r' => 'A'])->assertOk();
    paMark($this, $this->meena, 3, ['a' => 'A', 'r' => 'A'])->assertOk();
    paMark($this, $this->meena, 4, ['r' => 'A'])->assertOk();
    // Saving period 2 again tells nobody again.
    paMark($this, $this->pooja, 2, ['a' => 'A', 'r' => 'A'])->assertOk();

    $this->inSchool($this->tenant, function () {
        $titles = fn ($user) => Notification::query()->where('user_id', (string) $user->getKey())->pluck('title')->all();
        expect($titles($this->riyaParent))->toBe(['Riya Shah is marked absent today (3 December)'])
            ->and($titles($this->aaravParent))->toBe(['Aarav Patel missed period 2 (Science) today (3 December)']);
    });

    // Missing a later class after coming back is a new notice.
    paMark($this, $this->kiran, 5, ['a' => 'A'])->assertOk();
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('user_id', (string) $this->aaravParent->getKey())->latest()->value('title'))
        ->toBe('Aarav Patel missed period 5 (Physical Education) today (3 December)'));
});

it('lets the Principal switch an existing school between modes, and daily mode keeps HD', function () {
    $this->attendanceSettings($this->tenant, ['student_mode' => 'daily']);
    $this->actingWithToken($this->meena['user'])->putJson(paUrl($this), ['statuses' => [(string) $this->aarav->getKey() => 'HD']])->assertOk()->assertJsonPath('data.period', 0);
    $this->actingWithToken($this->meena['user'])->getJson(paUrl($this))->assertJsonPath('data.codes', ['P', 'A', 'L', 'HD']);
});

/** Publishes 7-B's timetable with these slots (from 1 December). */
function paPublishSlots(object $test, array $slots): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Kolkata'));
    $id = $test->actingWithToken($test->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $test->s7b->getKey(), 'effective_from' => '2026-12-01'])->assertCreated()->json('data.id');
    $revision = $test->actingWithToken($test->clerk['user'])->getJson("/api/v1/timetables/{$id}")->json('data.revision');
    $test->actingWithToken($test->clerk['user'])->withHeader('If-Match', '"r'.$revision.'"')->putJson("/api/v1/timetables/{$id}", ['slots' => $slots])->assertOk();
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/timetables/{$id}/publish")->assertOk();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
}

/** Half a day's approved leave (first or second half). */
function paHalfLeave(object $test, array $who, string $date, string $half): string
{
    $id = $test->actingWithToken($who['user'])->postJson('/api/v1/leave-requests', ['type_code' => 'CL', 'from' => $date, 'to' => $date, 'half_day' => $half, 'reason' => 'Doctor\'s appointment in the city'])->assertCreated()->json('data.id');
    $test->actingWithToken($test->clerk['user'])->postJson("/api/v1/leave-requests/{$id}/verify")->assertOk();
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/leave-requests/{$id}/approve")->assertOk();

    return $id;
}

/** @return list<string> */
function paAbsentTitles(object $test, $parent): array
{
    return $test->inSchool($test->tenant, fn () => Notification::query()->where('user_id', (string) $parent->getKey())->where('type', 'attendance.absent')->orderBy('created_at')->pluck('title')->all());
}

function paSummaryRow(object $test, string $date = '2026-12-03'): array
{
    return collect($test->actingWithToken($test->principal['user'])->getJson('/api/v1/attendance/summary?date='.$date)->assertOk()->json('data.sections'))->firstWhere('section', $test->s7b->label);
}

function paMentorCard(object $test): array
{
    return collect($test->actingWithToken($test->meena['user'])->getJson('/api/v1/me/dashboard')->assertOk()->json('data.cards'))->firstWhere('id', 'take_attendance.'.$test->s7b->getKey());
}

it('treats a teacher on half a day\'s leave as away only for that half of the day', function () {
    // Rakesh teaches periods 1 and 6 and is away the first half; Pooja teaches 2 and 7 and is away the second half (half_day_periods 4).
    $slots = [];
    foreach ([1, 2, 3, 4, 5, 6] as $day) {
        array_push($slots, paSlot($day, 1, $this->math, $this->rakesh), paSlot($day, 6, $this->math, $this->rakesh), paSlot($day, 2, $this->sci, $this->pooja), paSlot($day, 7, $this->sci, $this->pooja));
    }
    paPublishSlots($this, $slots);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Kolkata'));
    paHalfLeave($this, $this->rakesh, '2026-12-03', 'first');
    paHalfLeave($this, $this->pooja, '2026-12-03', 'second');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 15:00', 'Asia/Kolkata'));

    paMark($this, $this->rakesh, 1, [])->assertForbidden();
    paMark($this, $this->meena, 1, [])->assertOk();
    paMark($this, $this->rakesh, 6, [])->assertOk();
    paMark($this, $this->meena, 6, [])->assertForbidden()->assertJsonPath('error.code', 'period_has_teacher');

    paMark($this, $this->pooja, 2, [])->assertOk();
    paMark($this, $this->meena, 2, [])->assertForbidden();
    paMark($this, $this->pooja, 7, [])->assertForbidden();
    paMark($this, $this->meena, 7, [])->assertOk();
});

it('asks for cover only for the periods in the half of the day the teacher is away', function () {
    // Rakesh teaches periods 1 and 6 (first half 1-4, half_day_periods 4); Pooja teaches 2 and 7.
    $slots = [];
    foreach ([1, 2, 3, 4, 5, 6] as $day) {
        array_push($slots, paSlot($day, 1, $this->math, $this->rakesh), paSlot($day, 6, $this->math, $this->rakesh), paSlot($day, 2, $this->sci, $this->pooja), paSlot($day, 7, $this->sci, $this->pooja));
    }
    paPublishSlots($this, $slots);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Kolkata'));
    $first = paHalfLeave($this, $this->rakesh, '2026-12-03', 'first');
    $second = paHalfLeave($this, $this->pooja, '2026-12-03', 'second');

    $periods = fn (string $leave): array => array_values(array_map(fn ($r) => $r['period'], array_filter(
        $this->actingWithToken($this->principal['user'])->getJson("/api/v1/leave-requests/{$leave}")->assertOk()->json('data.cover_needed'),
        fn ($r) => $r['kind'] === 'period',
    )));
    $arranging = fn (string $leave): array => array_column($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/timetable/cover?leave_request_id={$leave}")->assertOk()->json('data'), 'period');

    expect($periods($first))->toBe([1])->and($arranging($first))->toBe([1])
        ->and($periods($second))->toBe([7])->and($arranging($second))->toBe([7]);

    // A whole day's leave still needs cover for every period.
    $whole = paLeave($this, $this->rakesh, '2026-12-04');
    expect($periods($whole))->toBe([1, 6])->and($arranging($whole))->toBe([1, 6]);
});

it('tells one notice for a run marked out of order', function () {
    paTimetable($this);
    // Aarav misses periods 2 and 3 after attending period 1, but period 3 is saved first.
    paMark($this, $this->meena, 3, ['a' => 'A'])->assertOk();
    paMark($this, $this->rakesh, 1, [])->assertOk();
    paMark($this, $this->pooja, 2, ['a' => 'A'])->assertOk();

    expect(paAbsentTitles($this, $this->aaravParent))->toBe(['Aarav Patel missed period 2 (Science) today (3 December)']);
});

it('tells a later run once the period before it is marked', function () {
    paTimetable($this);
    paMark($this, $this->rakesh, 1, ['a' => 'A'])->assertOk();
    // Period 3 is saved while period 2 is not marked yet: not known to continue period 1's run.
    paMark($this, $this->meena, 3, ['a' => 'A'])->assertOk();
    paMark($this, $this->pooja, 2, [])->assertOk();

    expect(paAbsentTitles($this, $this->aaravParent))->toBe([
        'Aarav Patel is marked absent today (3 December)',
        'Aarav Patel missed period 3 (Mathematics) today (3 December)',
    ]);
});

it('tells nobody about a child on approved leave, even when marked absent', function () {
    $id = $this->actingWithToken($this->aaravParent)->postJson('/api/v1/leave-requests', [
        'student_id' => (string) $this->aarav->getKey(), 'from' => '2026-12-03', 'to' => '2026-12-03', 'reason' => 'Fever since last night',
    ])->assertCreated()->json('data.id');
    $this->actingWithToken($this->meena['user'])->postJson("/api/v1/leave-requests/{$id}/approve")->assertOk();

    paMark($this, $this->meena, 1, ['a' => 'A'])->assertOk();
    expect(paAbsentTitles($this, $this->aaravParent))->toBe([]);
});

it('does not tell again in period mode about a day the daily register already told', function () {
    $this->attendanceSettings($this->tenant, ['student_mode' => 'daily']);
    $this->actingWithToken($this->meena['user'])->putJson(paUrl($this), ['statuses' => [(string) $this->aarav->getKey() => 'A']])->assertOk();
    $this->attendanceSettings($this->tenant, ['student_mode' => 'period']);
    paMark($this, $this->meena, 1, ['a' => 'A'])->assertOk();

    expect(paAbsentTitles($this, $this->aaravParent))->toBe(['Aarav Patel is marked absent today (3 December)']);
});

it('counts a daily register from before the switch in the daily summary', function () {
    $this->attendanceSettings($this->tenant, ['student_mode' => 'daily']);
    $this->actingWithToken($this->meena['user'])->putJson(paUrl($this), ['statuses' => [(string) $this->aarav->getKey() => 'A']])->assertOk();
    $this->attendanceSettings($this->tenant, ['student_mode' => 'period']);

    $row = paSummaryRow($this);
    expect($row)->toMatchArray(['marked' => true, 'percent' => 50.0])
        ->and($row['periods']['unmarked'])->toBe([])
        ->and($row['counts'])->toMatchArray(['P' => 1, 'A' => 1]);
});

it('stops counting periods marked before a holiday or a half day was approved', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 15:00', 'Asia/Kolkata'));
    paMark($this, $this->meena, 1, [])->assertOk();
    paMark($this, $this->meena, 2, [])->assertOk();
    paMark($this, $this->meena, 3, [])->assertOk();
    paMark($this, $this->meena, 6, ['a' => 'A'])->assertOk();
    paHalfDay($this, '2026-12-03');

    // Period 6 was not held after all: Aarav attended every period held, and period 4 is still to mark.
    $register = collect($this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/register?section_id='.$this->s7b->getKey().'&month=2026-12')->assertOk()->json('data.students'))->keyBy('name');
    expect($register['Aarav Patel']['marks']['2026-12-03'])->toBe('P')->and($register['Aarav Patel']['percent'])->toEqual(100);
    expect(paSummaryRow($this)['periods'])->toBe(['held' => 4, 'marked' => [1, 2, 3], 'unmarked' => [4]]);
    expect(paMentorCard($this)['data'])->toMatchArray(['marked' => false, 'periods' => ['held' => 4, 'expected' => 4, 'marked' => 3]]);

    // A holiday approved afterwards: the day is H and counts for nothing.
    $this->inSchool($this->tenant, fn () => CalendarEvent::create(['date' => '2026-12-03', 'end_date' => '2026-12-03', 'type' => 'holiday', 'title' => 'Founders day', 'status' => 'approved']));
    $register = collect($this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/register?section_id='.$this->s7b->getKey().'&month=2026-12')->assertOk()->json('data.students'))->keyBy('name');
    expect($register['Aarav Patel']['marks']['2026-12-03'])->toBe('H')->and($register['Aarav Patel']['percent'])->toBeNull();
});

it('expects only the periods with a lesson in the timetable to be marked', function () {
    paTimetable($this);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 12:30', 'Asia/Kolkata'));
    paMark($this, $this->rakesh, 1, [])->assertOk();
    paMark($this, $this->pooja, 2, [])->assertOk();
    paMark($this, $this->meena, 3, [])->assertOk();
    paMark($this, $this->meena, 4, [])->assertOk();
    paMark($this, $this->kiran, 5, [])->assertOk();

    expect(paSummaryRow($this)['periods']['unmarked'])->toBe([])
        ->and(paMentorCard($this)['data']['marked'])->toBeTrue();
});

it('works out a section\'s days with a bounded number of queries', function () {
    $this->inSchool($this->tenant, function () {
        foreach (range(1, 12) as $d) {
            AttendanceDay::create(['section_id' => (string) $this->s7b->getKey(), 'date' => sprintf('2026-11-%02d', $d), 'period' => 0, 'wing' => 'middle',
                'entries' => [['student_id' => (string) $this->aarav->getKey(), 'status' => 'P']], 'marked_by' => ['id' => 'x', 'name' => 'x'], 'marked_at' => now()]);
        }
        $db = DB::connection('mongodb');
        $db->flushQueryLog();
        $db->enableQueryLog();
        $days = app(AttendanceTally::class)->days((string) $this->s7b->getKey());
        $count = count($db->getQueryLog());
        $db->disableQueryLog();

        expect($days[(string) $this->aarav->getKey()])->toHaveCount(12)->and($count)->toBeLessThanOrEqual(6);
    });
});
