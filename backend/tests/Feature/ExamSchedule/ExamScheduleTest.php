<?php

use App\Modules\Assessment\Domain\Assessments;
use App\Modules\Assessment\Models\Paper;
use App\Modules\Communication\Models\Notification;
use App\Modules\ExamSchedule\Models\ExamSlot;
use App\Modules\Identity\Domain\Role;
use App\Modules\Leave\Http\Controllers\LeaveSetupController;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use Carbon\CarbonImmutable;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| The half-yearly date sheet and invigilation. Today is Tuesday 1 December
| 2026; the exam runs 14-19 December.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('EX-BPL', ['modules' => ['attendance', 'leave', 'assessment', 'timetable', 'exam_schedule']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->currentYear($this->tenant);
    $this->inSchool($this->tenant, fn () => LeaveSetupController::addStarterTypes());

    $seven = $this->makeClass($this->tenant, '7', ['A', 'B'], 'middle');
    [$this->s7a, $this->s7b] = [$seven['A'], $seven['B']];
    $this->s8a = $this->makeClass($this->tenant, '8', ['A'], 'middle')['A'];
    $this->class7 = $this->classOf($this->tenant, $this->s7a);
    $this->math = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');
    $this->sci = $this->makeSubject($this->tenant, 'SCI', 'Science');

    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->anjali = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->rakesh = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->pooja = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->makeClassTeacher($this->tenant, $this->s7b, $this->anjali['staff']);
    foreach ([[$this->s7a, $this->math, $this->anjali], [$this->s7b, $this->math, $this->anjali], [$this->s7a, $this->sci, $this->rakesh], [$this->s7b, $this->sci, $this->rakesh], [$this->s8a, $this->math, $this->pooja]] as [$s, $sub, $who]) {
        $this->assignTeacher($this->tenant, $s, $sub, $who['staff']);
    }

    $papers = [];
    foreach ([$this->s7a, $this->s7b, $this->s8a] as $section) {
        foreach ([$this->math, $this->sci] as $subject) {
            $papers[] = ['section_id' => (string) $section->getKey(), 'subject_id' => (string) $subject->getKey(), 'max_marks' => 80];
        }
    }
    $this->exam = $this->inSchool($this->tenant, fn () => app(Assessments::class)->create($this->clerk['user'], [
        'kind' => 'exam', 'type' => 'half_yearly', 'name' => 'Half-yearly exam', 'term' => 'Term 2', 'from' => '2026-12-14', 'to' => '2026-12-19', 'papers' => $papers,
    ]));
    $this->examId = (string) $this->exam->getKey();
    $this->url = "/api/v1/exams/{$this->examId}/datesheet?class_id=".$this->class7->getKey();
});

afterEach(fn () => CarbonImmutable::setTestNow());

function sheetRows(object $test, array $overrides = []): array
{
    return array_values(array_merge([
        'MATH' => ['subject_id' => (string) $test->math->getKey(), 'date' => '2026-12-14', 'starts' => '09:00', 'ends' => '12:00', 'rooms' => [(string) $test->s7a->getKey() => 'Room 7A', (string) $test->s7b->getKey() => 'Room 7B']],
        'SCI' => ['subject_id' => (string) $test->sci->getKey(), 'date' => '2026-12-15', 'starts' => '09:00', 'ends' => '12:00', 'rooms' => [(string) $test->s7a->getKey() => 'Room 7A', (string) $test->s7b->getKey() => 'Room 7B']],
    ], $overrides));
}

it('builds Class 7\'s half-yearly date sheet and publishes it to Class 7 families only', function () {
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertOk()
        ->assertJsonPath('data.published', false)->assertJsonPath('data.rows.0.subject', 'Mathematics')->assertJsonPath('data.rows.0.papers.1.room', 'Room 7B');

    $aarav = $this->enrol($this->tenant, $this->s7b, 'Aarav Patel');
    $kabir = $this->enrol($this->tenant, $this->s8a, 'Kabir Shah');
    $parent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $aarav)));
    $other = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $kabir)));

    // A draft is the office's only.
    $this->actingWithToken($parent)->getJson($this->url)->assertNotFound();
    $this->actingWithToken($this->anjali['user'])->getJson($this->url)->assertNotFound();
    $this->actingWithToken($this->anjali['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertForbidden();

    $this->actingWithToken($this->clerk['user'])->postJson("/api/v1/exams/{$this->examId}/datesheet/publish", ['class_id' => (string) $this->class7->getKey()])->assertOk()->assertJsonPath('data.published', true);
    $this->actingWithToken($parent)->getJson($this->url)->assertOk()->assertJsonPath('data.rows.0.date', '2026-12-14')->assertJsonPath('data.rows.0.papers.0.invigilators', []);
    $this->actingWithToken($this->anjali['user'])->getJson($this->url)->assertOk();
    $this->actingWithToken($other)->getJson($this->url)->assertNotFound();
    expect($this->actingWithToken($other)->getJson('/api/v1/exams/datesheets')->json('data'))->toBe([]);

    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('type', 'exams.datesheet')->pluck('user_id')->all())->toBe([(string) $parent->getKey()])
        ->and(Notification::query()->where('type', 'exams.datesheet')->value('title'))->toBe('An exam date sheet was published'));
});

it('refuses a section with two papers at once and a room booked twice', function () {
    $sameTime = sheetRows($this, ['SCI' => ['subject_id' => (string) $this->sci->getKey(), 'date' => '2026-12-14', 'starts' => '11:00', 'ends' => '13:00', 'rooms' => []]]);
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => $sameTime])->assertStatus(422)
        ->assertJsonPath('error.code', 'date_sheet_clash')->assertJsonPath('error.details.kind', 'section');

    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertOk();
    // Class 8 in Room 7A at the same time as 7-A's Mathematics.
    $url8 = "/api/v1/exams/{$this->examId}/datesheet?class_id=".$this->classOf($this->tenant, $this->s8a)->getKey();
    $this->actingWithToken($this->clerk['user'])->putJson($url8, ['rows' => [['subject_id' => (string) $this->math->getKey(), 'date' => '2026-12-14', 'starts' => '10:00', 'ends' => '13:00', 'rooms' => [(string) $this->s8a->getKey() => 'room 7a']]]])
        ->assertStatus(422)->assertJsonPath('error.details.kind', 'room');
    $this->actingWithToken($this->clerk['user'])->putJson($url8, ['rows' => [['subject_id' => (string) $this->math->getKey(), 'date' => '2026-12-14', 'starts' => '10:00', 'ends' => '13:00', 'rooms' => [(string) $this->s8a->getKey() => 'Hall']]]])->assertOk();
    // Outside the exam's dates.
    $this->actingWithToken($this->clerk['user'])->putJson($url8, ['rows' => [['subject_id' => (string) $this->sci->getKey(), 'date' => '2026-12-21', 'starts' => '09:00', 'ends' => '12:00']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'date_sheet_outside_exam');
});

it('gives no invigilation duty to a teacher on leave, teaching or already invigilating, and spreads duties fairly', function () {
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertOk();
    [$slot7a, $slot7b] = $this->inSchool($this->tenant, fn () => ExamSlot::query()->where('subject_name', 'Mathematics')->orderBy('section_label')->get()->map(fn ($s) => (string) $s->getKey())->all());

    // Anjali is on approved leave on 14 December.
    $leave = $this->actingWithToken($this->anjali['user'])->postJson('/api/v1/leave-requests', ['type_code' => 'CL', 'from' => '2026-12-14', 'to' => '2026-12-14', 'reason' => 'Family function at home'])->json('data.id');
    $this->actingWithToken($this->clerk['user'])->postJson("/api/v1/leave-requests/{$leave}/verify")->assertOk();
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/leave-requests/{$leave}/approve")->assertOk();

    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $slot7a, 'teacher_id' => (string) $this->anjali['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'invigilation_on_leave');
    $names = array_column($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/exams/slots/{$slot7a}/suggestions")->assertOk()->json('data'), 'staff_id');
    expect($names)->not->toContain((string) $this->anjali['staff']->getKey());

    // Rakesh takes 7-A; he cannot also watch 7-B at the same time.
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $slot7a, 'teacher_id' => (string) $this->rakesh['staff']->getKey()])->assertCreated();
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $slot7b, 'teacher_id' => (string) $this->rakesh['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'invigilation_busy');
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $slot7a, 'teacher_id' => (string) $this->rakesh['staff']->getKey()])->assertStatus(409);

    // Fewest duties first: for 7-B Science (another day) Pooja (0) comes before Rakesh (1).
    $sci7b = $this->inSchool($this->tenant, fn () => (string) ExamSlot::query()->where('subject_name', 'Science')->where('section_label', '7-B')->value('_id'));
    $order = array_column($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/exams/slots/{$sci7b}/suggestions")->json('data'), 'staff_id');
    expect(array_search((string) $this->pooja['staff']->getKey(), $order, true))->toBeLessThan(array_search((string) $this->rakesh['staff']->getKey(), $order, true));

    $counts = $this->actingWithToken($this->clerk['user'])->getJson("/api/v1/exams/{$this->examId}/duties")->assertOk()->json('data.counts');
    expect($counts)->toBe([['teacher_id' => (string) $this->rakesh['staff']->getKey(), 'name' => $this->rakesh['staff']->name, 'duties' => 1]]);

    // The teacher is told without details and sees the duty.
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('user_id', (string) $this->rakesh['user']->getKey())->where('type', 'exams.duty')->value('title'))->toBe('Your invigilation duties have changed'));
    $this->actingWithToken($this->rakesh['user'])->getJson('/api/v1/exams/duties/me')->assertOk()->assertJsonPath('data.0.room', 'Room 7A')->assertJsonPath('data.0.subject', 'Mathematics');
    $this->actingWithToken($this->rakesh['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $sci7b, 'teacher_id' => (string) $this->pooja['staff']->getKey()])->assertForbidden();

    // A paper with invigilators cannot be moved until they are removed.
    $moved = sheetRows($this, ['MATH' => ['subject_id' => (string) $this->math->getKey(), 'date' => '2026-12-16', 'starts' => '09:00', 'ends' => '12:00', 'rooms' => [(string) $this->s7a->getKey() => 'Room 7A', (string) $this->s7b->getKey() => 'Room 7B']]]);
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => $moved])->assertStatus(409)->assertJsonPath('error.code', 'date_sheet_has_duties');
});

it('keeps a teacher who is teaching then off the duty, and holds the daily limit', function () {
    // Rakesh teaches 8-A on Mondays in period 2 (08:40-09:20).
    $draft = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $this->s8a->getKey(), 'effective_from' => '2026-12-01'])->json('data');
    $this->assignTeacher($this->tenant, $this->s8a, $this->sci, $this->rakesh['staff']);
    $this->actingWithToken($this->clerk['user'])->withHeader('If-Match', '"r'.$draft['revision'].'"')->putJson("/api/v1/timetables/{$draft['id']}", ['slots' => [
        ['day' => 1, 'period' => 2, 'subject_id' => (string) $this->sci->getKey(), 'teacher_id' => (string) $this->rakesh['staff']->getKey()],
    ]])->assertOk();
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/timetables/{$draft['id']}/publish")->assertOk();

    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertOk(); // Mathematics: Monday 14 Dec, 09:00-12:00
    $slot = $this->inSchool($this->tenant, fn () => (string) ExamSlot::query()->where('subject_name', 'Mathematics')->where('section_label', '7-A')->value('_id'));
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $slot, 'teacher_id' => (string) $this->rakesh['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'invigilation_busy')->assertJsonPath('error.details.reason', 'teaching');

    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['exam_schedule'] = ['max_duties_per_day' => 1];
        $configs->save($this->chief, $body, $configs->current()->version);
    });
    $sci = $this->inSchool($this->tenant, fn () => ExamSlot::query()->where('subject_name', 'Science')->orderBy('section_label')->get()->map(fn ($s) => (string) $s->getKey())->all());
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this, ['SCI' => ['subject_id' => (string) $this->sci->getKey(), 'date' => '2026-12-15', 'starts' => '09:00', 'ends' => '10:00', 'rooms' => [(string) $this->s7a->getKey() => 'Room 7A', (string) $this->s7b->getKey() => 'Room 7B']]])])->assertOk();
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $sci[0], 'teacher_id' => (string) $this->pooja['staff']->getKey()])->assertCreated();
    // 8-A Science later the same day: free then, but one duty a day is the limit.
    $url8 = "/api/v1/exams/{$this->examId}/datesheet?class_id=".$this->classOf($this->tenant, $this->s8a)->getKey();
    $this->actingWithToken($this->clerk['user'])->putJson($url8, ['rows' => [['subject_id' => (string) $this->sci->getKey(), 'date' => '2026-12-15', 'starts' => '11:00', 'ends' => '12:00', 'rooms' => [(string) $this->s8a->getKey() => 'Hall']]]])->assertOk();
    $sci8 = $this->inSchool($this->tenant, fn () => (string) ExamSlot::query()->where('subject_name', 'Science')->where('section_label', '8-A')->value('_id'));
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $sci8, 'teacher_id' => (string) $this->pooja['staff']->getKey()])
        ->assertStatus(422)->assertJsonPath('error.code', 'invigilation_too_many');
});

it('answers 403 module_disabled when the exam schedule module is off', function () {
    $other = $this->activeSchool('NOEX-BPL', ['modules' => ['assessment']]);
    $clerk = $this->staffMember($other['tenant'], Role::Clerk);
    $this->actingWithToken($clerk['user'])->getJson('/api/v1/exams/datesheets')->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
});

it('keeps a published date sheet visible when a paper is added, and tells families when it changes', function () {
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertOk();
    $this->actingWithToken($this->clerk['user'])->postJson("/api/v1/exams/{$this->examId}/datesheet/publish", ['class_id' => (string) $this->class7->getKey()])->assertOk();
    $aarav = $this->enrol($this->tenant, $this->s7b, 'Aarav Patel');
    $parent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $aarav)));

    // English is added to the exam for 7-A after publishing.
    $eng = $this->makeSubject($this->tenant, 'ENG', 'English');
    $this->inSchool($this->tenant, fn () => Paper::create([
        'assessment_id' => $this->examId, 'year_id' => (string) $this->exam->year_id, 'section_id' => (string) $this->s7a->getKey(), 'section_label' => '7-A', 'wing' => 'middle',
        'subject_id' => (string) $eng->getKey(), 'subject_name' => 'English', 'max_marks' => 80, 'status' => Paper::DRAFT,
    ]));
    $sheet = $this->actingWithToken($parent)->getJson($this->url)->assertOk()->assertJsonPath('data.published', true)->json('data.rows');
    expect(collect($sheet)->firstWhere('subject', 'English')['date'])->toBeNull();

    // Scheduling it changes a sheet families already saw: they are told (no details).
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => [['subject_id' => (string) $eng->getKey(), 'date' => '2026-12-16', 'starts' => '09:00', 'ends' => '12:00', 'rooms' => [(string) $this->s7a->getKey() => 'Room 7A']]]])
        ->assertOk()->assertJsonPath('data.published', true);
    $this->actingWithToken($parent)->getJson($this->url)->assertOk();
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('user_id', (string) $parent->getKey())->where('type', 'exams.datesheet')->pluck('title')->all())->toBe(['An exam date sheet has changed']));
});

it('does not count timetabled lessons as teaching once the timetable module is off', function () {
    $draft = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => (string) $this->s8a->getKey(), 'effective_from' => '2026-12-01'])->json('data');
    $this->assignTeacher($this->tenant, $this->s8a, $this->sci, $this->rakesh['staff']);
    $this->actingWithToken($this->clerk['user'])->withHeader('If-Match', '"r'.$draft['revision'].'"')->putJson("/api/v1/timetables/{$draft['id']}", ['slots' => [
        ['day' => 1, 'period' => 2, 'subject_id' => (string) $this->sci->getKey(), 'teacher_id' => (string) $this->rakesh['staff']->getKey()],
    ]])->assertOk();
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/timetables/{$draft['id']}/publish")->assertOk();
    $this->actingWithToken($this->clerk['user'])->putJson($this->url, ['rows' => sheetRows($this)])->assertOk();
    $slot = $this->inSchool($this->tenant, fn () => (string) ExamSlot::query()->where('subject_name', 'Mathematics')->where('section_label', '7-A')->value('_id'));

    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['modules']['timetable'] = false;
        $configs->save($this->chief, $body, $configs->current()->version);
    });
    expect(array_column($this->actingWithToken($this->clerk['user'])->getJson("/api/v1/exams/slots/{$slot}/suggestions")->json('data'), 'staff_id'))->toContain((string) $this->rakesh['staff']->getKey());
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/exams/duties', ['exam_slot_id' => $slot, 'teacher_id' => (string) $this->rakesh['staff']->getKey()])->assertCreated();
});
