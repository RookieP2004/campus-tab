<?php

use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\Assessment\Models\Assessment;
use App\Modules\Assessment\Models\Paper;
use App\Modules\Attendance\Models\AttendanceDay;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Communication\Models\Notification;
use App\Modules\Identity\Domain\Role;
use App\Modules\Leave\Http\Controllers\LeaveSetupController;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\People\Models\Enrolment;
use App\Modules\Reports\Domain\ResultBuilder;
use App\Modules\Reports\Models\ReportCard;
use Carbon\CarbonImmutable;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Electives (decision 0021). Thursday 3 December 2026, 09:00. Class 11 has
| sections A and B (senior wing). 11-A takes English (compulsory, Esha)
| and chooses Sanskrit (Suresh) or French (Farah). Aarav and Kabir take
| Sanskrit, Riya French. Meera is 11-A's Class Mentor. Zoya is in 11-B,
| where Suresh teaches nothing.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('ELEC-BPL', ['modules' => ['attendance', 'leave', 'timetable', 'assessment', 'reports', 'ptm']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->year = $this->currentYear($this->tenant);

    $eleven = $this->makeClass($this->tenant, '11', ['A', 'B'], 'senior');
    [$this->s11a, $this->s11b] = [$eleven['A'], $eleven['B']];
    $this->eng = $this->makeSubject($this->tenant, 'ENG', 'English');
    $this->sans = elElective($this, 'SANS', 'Sanskrit');
    $this->fren = elElective($this, 'FREN', 'French');

    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->vp = $this->staffMember($this->tenant, Role::VicePrincipal, ['wings' => ['senior']]);
    $this->meera = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->esha = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->suresh = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->farah = $this->staffMember($this->tenant, Role::SubjectTeacher);

    $this->makeClassTeacher($this->tenant, $this->s11a, $this->meera['staff']);
    $this->assignTeacher($this->tenant, $this->s11a, $this->eng, $this->esha['staff']);
    $this->assignTeacher($this->tenant, $this->s11a, $this->sans, $this->suresh['staff']);
    $this->assignTeacher($this->tenant, $this->s11a, $this->fren, $this->farah['staff']);
    $this->assignTeacher($this->tenant, $this->s11b, $this->eng, $this->esha['staff']);

    $this->aarav = $this->enrol($this->tenant, $this->s11a, 'Aarav Mehta');
    $this->kabir = $this->enrol($this->tenant, $this->s11a, 'Kabir Rao');
    $this->riya = $this->enrol($this->tenant, $this->s11a, 'Riya Sen');
    $this->zoya = $this->enrol($this->tenant, $this->s11b, 'Zoya Khan');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function elElective(object $test, string $code, string $name): Subject
{
    $subject = $test->makeSubject($test->tenant, $code, $name);
    $test->inSchool($test->tenant, fn () => $subject->forceFill(['elective' => true])->save());

    return $subject;
}

function elId(object $model): string
{
    return (string) $model->getKey();
}

/** Aarav and Kabir take Sanskrit, Riya French: set by the Class Mentor in one go. */
function elChoose(object $test): void
{
    $test->actingWithToken($test->meera['user'])->putJson('/api/v1/sections/'.elId($test->s11a).'/electives', ['choices' => [
        elId($test->aarav) => [elId($test->sans)],
        elId($test->kabir) => [elId($test->sans)],
        elId($test->riya) => [elId($test->fren)],
    ]])->assertOk()->assertJsonPath('meta.changed', 3);
}

/** @return list<string> */
function elNames(array $rows): array
{
    $names = array_map(fn (array $r) => $r['name'], $rows);
    sort($names);

    return $names;
}

function elTimetable(object $test): void
{
    $slot = fn (int $day, int $period, object $subject, array $who) => ['day' => $day, 'period' => $period, 'subject_id' => elId($subject), 'teacher_id' => elId($who['staff']), 'room' => null];
    $slots = [];
    foreach ([1, 2, 3, 4, 5, 6] as $day) {
        array_push($slots, $slot($day, 1, $test->eng, $test->esha), $slot($day, 2, $test->sans, $test->suresh), $slot($day, 3, $test->fren, $test->farah));
    }
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Kolkata'));
    $id = $test->actingWithToken($test->clerk['user'])->postJson('/api/v1/timetables', ['section_id' => elId($test->s11a), 'effective_from' => '2026-12-01'])->assertCreated()->json('data.id');
    $revision = $test->actingWithToken($test->clerk['user'])->getJson("/api/v1/timetables/{$id}")->json('data.revision');
    $test->actingWithToken($test->clerk['user'])->withHeader('If-Match', '"r'.$revision.'"')->putJson("/api/v1/timetables/{$id}", ['slots' => $slots])->assertOk();
    $test->actingWithToken($test->principal['user'])->postJson("/api/v1/timetables/{$id}/publish")->assertOk();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
}

function elRegister(object $test, int $period): string
{
    return '/api/v1/attendance/sections/'.elId($test->s11a).'/days/2026-12-03?period='.$period;
}

it('lets the Class Mentor, the Clerk, the Principal and the wing\'s Vice Principal set electives, and never a subject teacher', function () {
    elChoose($this);

    // The section screen: students x the section's electives (English is compulsory, so not a column).
    $grid = $this->actingWithToken($this->meera['user'])->getJson('/api/v1/sections/'.elId($this->s11a).'/electives')->assertOk()->json('data');
    expect(array_column($grid['subjects'], 'name'))->toBe(['French', 'Sanskrit'])
        ->and(collect($grid['students'])->firstWhere('name', 'Riya Sen')['electives'])->toBe([elId($this->fren)]);

    // The office on the profile.
    $this->actingWithToken($this->clerk['user'])->putJson('/api/v1/students/'.elId($this->riya).'/electives', ['subject_ids' => [elId($this->fren), elId($this->sans)]])
        ->assertOk()->assertJsonPath('data.can_set', true)->assertJsonCount(2, 'data.chosen');
    $this->actingWithToken($this->principal['user'])->putJson('/api/v1/students/'.elId($this->riya).'/electives', ['subject_ids' => [elId($this->fren)]])->assertOk();
    $this->actingWithToken($this->vp['user'])->putJson('/api/v1/students/'.elId($this->riya).'/electives', ['subject_ids' => [elId($this->fren)]])->assertOk();
    $this->actingWithToken($this->meera['user'])->getJson('/api/v1/students/'.elId($this->riya))->assertOk()
        ->assertJsonPath('data.electives.chosen', [elId($this->fren)])->assertJsonPath('data.electives.can_set', true);

    // A subject teacher may not, even for their own elective; nor another section's mentor.
    $this->actingWithToken($this->suresh['user'])->putJson('/api/v1/students/'.elId($this->riya).'/electives', ['subject_ids' => [elId($this->sans)]])->assertForbidden();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/sections/'.elId($this->s11a).'/electives')->assertForbidden();
    $other = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->makeClassTeacher($this->tenant, $this->s11b, $other['staff']);
    $this->actingWithToken($other['user'])->putJson('/api/v1/sections/'.elId($this->s11a).'/electives', ['choices' => [elId($this->riya) => []]])->assertForbidden();

    // Only electives taught in the section; only its own students.
    $this->actingWithToken($this->meera['user'])->putJson('/api/v1/students/'.elId($this->riya).'/electives', ['subject_ids' => [elId($this->eng)]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'elective_not_offered');
    $this->actingWithToken($this->meera['user'])->putJson('/api/v1/sections/'.elId($this->s11a).'/electives', ['choices' => [elId($this->zoya) => []]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'student_not_in_section');

    // Every change is audited on the enrolment.
    $this->inSchool($this->tenant, fn () => expect(AuditLog::query()->where('entity', 'enrolments')->count())->toBeGreaterThanOrEqual(3));
});

it('lists, searches and opens only the students a teacher teaches, and for an elective only its takers', function () {
    elChoose($this);

    expect(elNames($this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students')->assertOk()->json('data')))->toBe(['Aarav Mehta', 'Kabir Rao'])
        ->and(elNames($this->actingWithToken($this->farah['user'])->getJson('/api/v1/students?section_id='.elId($this->s11a))->json('data')))->toBe(['Riya Sen'])
        ->and(elNames($this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students?section_id='.elId($this->s11b))->json('data')))->toBe([])
        ->and(elNames($this->actingWithToken($this->esha['user'])->getJson('/api/v1/students')->json('data')))->toBe(['Aarav Mehta', 'Kabir Rao', 'Riya Sen', 'Zoya Khan'])
        ->and(elNames($this->actingWithToken($this->meera['user'])->getJson('/api/v1/students')->json('data')))->toBe(['Aarav Mehta', 'Kabir Rao', 'Riya Sen']);

    // Search: the list's own search and the command palette.
    expect($this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students?q=Riya')->json('data'))->toBe([])
        ->and($this->actingWithToken($this->suresh['user'])->getJson('/api/v1/me/search?q=Riya')->assertOk()->json('data'))->toBe([])
        ->and($this->actingWithToken($this->suresh['user'])->getJson('/api/v1/me/search?q=Zoya')->json('data'))->toBe([])
        ->and(array_column($this->actingWithToken($this->suresh['user'])->getJson('/api/v1/me/search?q=Aarav')->json('data'), 'label'))->toBe(['Aarav Mehta']);

    // Guessing an id: the profile, the attendance page and the results are closed.
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students/'.elId($this->aarav))->assertOk();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students/'.elId($this->riya))->assertForbidden();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students/'.elId($this->zoya))->assertForbidden();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/attendance/students/'.elId($this->riya))->assertNotFound();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/attendance/students/'.elId($this->zoya))->assertNotFound();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/attendance/students/'.elId($this->aarav))->assertOk();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/results/students/'.elId($this->riya))->assertForbidden();

    // A sibling's id is not shown to a teacher (only how many).
    $guardians = $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/students/'.elId($this->aarav))->json('data.guardians');
    expect($guardians[0]['student_ids'])->toBe([elId($this->aarav)])->and($guardians[0])->toHaveKey('siblings');
});

it('lists only the takers in an elective period register, keeps the whole section for the mentor in other periods, and counts only their periods', function () {
    elChoose($this);
    elTimetable($this);

    // Period 1 English: the whole section. Period 2 Sanskrit: only its takers, for everyone.
    expect(elNames($this->actingWithToken($this->meera['user'])->getJson(elRegister($this, 1))->assertOk()->json('data.students')))->toBe(['Aarav Mehta', 'Kabir Rao', 'Riya Sen'])
        ->and(elNames($this->actingWithToken($this->meera['user'])->getJson(elRegister($this, 2))->assertOk()->json('data.students')))->toBe(['Aarav Mehta', 'Kabir Rao'])
        ->and(elNames($this->actingWithToken($this->clerk['user'])->getJson(elRegister($this, 3))->assertOk()->json('data.students')))->toBe(['Riya Sen'])
        ->and(elNames($this->actingWithToken($this->suresh['user'])->getJson(elRegister($this, 2))->assertOk()->json('data.students')))->toBe(['Aarav Mehta', 'Kabir Rao']);

    // Suresh opening another period of 11-A still sees only his own students.
    expect(elNames($this->actingWithToken($this->suresh['user'])->getJson(elRegister($this, 1))->assertOk()->json('data.students')))->toBe(['Aarav Mehta', 'Kabir Rao']);

    // He cannot mark a student who does not take Sanskrit.
    $this->actingWithToken($this->suresh['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => [elId($this->riya) => 'A']])
        ->assertUnprocessable()->assertJsonPath('error.code', 'student_not_in_section');
    $this->actingWithToken($this->suresh['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => [elId($this->aarav) => 'A']])->assertOk();
    $this->actingWithToken($this->esha['user'])->putJson(elRegister($this, 1), ['period' => 1, 'statuses' => []])->assertOk();

    // The % counts only the periods each student had: Riya one, Aarav two (one missed).
    $month = $this->actingWithToken($this->principal['user'])->getJson('/api/v1/attendance/register?section_id='.elId($this->s11a).'&month=2026-12')->assertOk()->json('data.students');
    $by = collect($month)->keyBy('name');
    expect($by['Riya Sen']['periods'])->toBe(['attended' => 1, 'held' => 1])->and($by['Riya Sen']['percent'])->toEqual(100)
        ->and($by['Aarav Mehta']['periods'])->toBe(['attended' => 1, 'held' => 2])->and($by['Aarav Mehta']['percent'])->toEqual(50);

    // Suresh's monthly register and the paper template hold only his students.
    $mine = $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/attendance/register?section_id='.elId($this->s11a).'&month=2026-12')->assertOk()->json('data.students');
    expect(elNames($mine))->toBe(['Aarav Mehta', 'Kabir Rao']);
});

it('holds only the takers in an elective markbook and refuses a mark for anyone else', function () {
    elChoose($this);
    $paper = $this->inSchool($this->tenant, function () {
        $test = Assessment::create(['year_id' => elId($this->year), 'kind' => 'class_test', 'type' => 'weekly', 'name' => 'Sanskrit test 1', 'from' => '2026-12-03', 'to' => '2026-12-03']);

        return Paper::create([
            'assessment_id' => elId($test), 'year_id' => elId($this->year), 'section_id' => elId($this->s11a), 'section_label' => $this->s11a->label, 'wing' => 'senior',
            'subject_id' => elId($this->sans), 'subject_name' => 'Sanskrit', 'max_marks' => 20, 'status' => Paper::OPEN, 'class_test' => true,
        ]);
    });

    $rows = $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/papers/'.elId($paper))->assertOk()->json('data.rows');
    expect(elNames($rows))->toBe(['Aarav Mehta', 'Kabir Rao']);
    $this->actingWithToken($this->clerk['user'])->getJson('/api/v1/papers/'.elId($paper))->assertOk()->assertJsonCount(2, 'data.rows');

    $this->actingWithToken($this->suresh['user'])->withHeader('If-Match', '"v1"')->putJson('/api/v1/papers/'.elId($paper).'/marks', ['marks' => [elId($this->riya) => ['value' => 10]]])
        ->assertUnprocessable()->assertJsonPath('error.code', 'student_not_in_section');
    $this->actingWithToken($this->suresh['user'])->withHeader('If-Match', '"v1"')->putJson('/api/v1/papers/'.elId($paper).'/marks', ['marks' => [elId($this->aarav) => ['value' => 15]]])->assertOk();

    // Farah never opens the Sanskrit paper.
    $this->actingWithToken($this->farah['user'])->getJson('/api/v1/papers/'.elId($paper))->assertStatus(404);
});

it('puts only a student\'s own electives on their report card and shows an elective teacher only its takers\' cards', function () {
    elChoose($this);
    // Old data: each paper has a cell for every student.
    $this->inSchool($this->tenant, function () {
        $term = Assessment::create(['year_id' => elId($this->year), 'kind' => 'exam', 'type' => 'term', 'term' => 'T1', 'name' => 'Term 1', 'from' => '2026-11-01', 'to' => '2026-11-10']);
        foreach ([[$this->eng, 'English'], [$this->sans, 'Sanskrit'], [$this->fren, 'French']] as [$subject, $name]) {
            Paper::create([
                'assessment_id' => elId($term), 'year_id' => elId($this->year), 'section_id' => elId($this->s11a), 'section_label' => $this->s11a->label, 'wing' => 'senior',
                'subject_id' => elId($subject), 'subject_name' => $name, 'max_marks' => 80, 'status' => Paper::LOCKED,
                'marks' => array_map(fn ($s) => ['student_id' => elId($s), 'value' => 60, 'code' => null, 'remark' => null], [$this->aarav, $this->kabir, $this->riya]),
            ]);
        }
    });

    $entries = $this->inSchool($this->tenant, fn () => app(ResultBuilder::class)->entries($this->sectionModel($this->tenant, elId($this->s11a)))['entries']);
    $subjectsOf = fn ($student) => collect($entries[elId($student)] ?? [])->pluck('subject')->unique()->sort()->values()->all();
    expect($subjectsOf($this->aarav))->toBe(['English', 'Sanskrit'])->and($subjectsOf($this->riya))->toBe(['English', 'French']);

    // Cards for the three, built from those entries.
    $cards = $this->inSchool($this->tenant, function () use ($entries) {
        $out = [];
        foreach ([$this->aarav, $this->kabir, $this->riya] as $student) {
            $subjects = collect($entries[elId($student)])->map(fn ($e) => ['subject_id' => $e['subject_id'], 'subject' => $e['subject'], 'terms' => [], 'percent' => '75', 'grade' => 'B1', 'passed' => true, 'grace' => null])->values()->all();
            $out[$student->name] = ReportCard::create([
                'year_id' => elId($this->year), 'year_name' => '2026-27', 'student_id' => elId($student), 'student_name' => $student->name,
                'section_id' => elId($this->s11a), 'section_label' => $this->s11a->label, 'wing' => 'senior', 'template_id' => 'tpl', 'scheme_id' => 'sch',
                'version' => 1, 'status' => ReportCard::DRAFT, 'snapshot' => ['subjects' => $subjects, 'overall' => ['percent' => '75', 'grade' => 'B1', 'result' => 'pass']],
                'remarks' => [], 'co_scholastic' => [], 'history' => [],
            ]);
        }

        return $out;
    });

    // Suresh: only Sanskrit takers' cards, each cut to Sanskrit.
    $section = $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/report-cards/sections/'.elId($this->s11a))->assertOk()->json('data.cards');
    expect(collect($section)->pluck('student.name')->sort()->values()->all())->toBe(['Aarav Mehta', 'Kabir Rao'])
        ->and(collect($section[0]['snapshot']['subjects'])->pluck('subject')->all())->toBe(['Sanskrit']);
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/report-cards/'.elId($cards['Riya Sen']))->assertNotFound();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/report-cards/students/'.elId($this->riya))->assertNotFound();
    $this->actingWithToken($this->suresh['user'])->getJson('/api/v1/report-cards/students/'.elId($this->zoya))->assertNotFound();
    $this->actingWithToken($this->suresh['user'])->putJson('/api/v1/report-cards/'.elId($cards['Riya Sen']).'/remarks', ['subjects' => [elId($this->sans) => 'Good effort']])->assertStatus(404);
    $this->actingWithToken($this->suresh['user'])->putJson('/api/v1/report-cards/'.elId($cards['Aarav Mehta']).'/remarks', ['subjects' => [elId($this->sans) => 'Good effort']])->assertOk();

    // The Class Mentor sees Riya's whole card: English and French, never Sanskrit.
    $riya = $this->actingWithToken($this->meera['user'])->getJson('/api/v1/report-cards/'.elId($cards['Riya Sen']))->assertOk()->json('data.snapshot.subjects');
    expect(collect($riya)->pluck('subject')->sort()->values()->all())->toBe(['English', 'French']);
});

it('lets a parent book only teachers who teach their child, and tells only the takers\' parents of an elective teacher\'s slots', function () {
    elChoose($this);
    $riyaParent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->riya)));
    $aaravParent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->aarav)));
    $class = $this->classOf($this->tenant, $this->s11a);
    $meeting = $this->actingWithToken($this->principal['user'])->postJson('/api/v1/ptm/meetings', [
        'title' => 'Term 1 meeting', 'date' => '2026-12-05', 'starts' => '09:00', 'ends' => '12:00', 'class_ids' => [elId($class)],
    ])->assertCreated()->json('data.id');
    $slots = $this->actingWithToken($this->suresh['user'])->postJson("/api/v1/ptm/meetings/{$meeting}/slots", ['starts' => '09:00', 'ends' => '10:00', 'minutes' => 10])->assertCreated()->json('data');

    $told = $this->inSchool($this->tenant, fn () => Notification::query()->where('type', 'ptm.open')->pluck('user_id')->map(fn ($id) => (string) $id)->all());
    expect($told)->toContain(elId($aaravParent))->not->toContain(elId($riyaParent));

    // Riya's parent sees no Sanskrit teacher and cannot book him.
    $teachers = collect($this->actingWithToken($riyaParent)->getJson("/api/v1/ptm/meetings/{$meeting}")->assertOk()->json('data.children.0.teachers'))->pluck('teacher_id')->all();
    expect($teachers)->toContain(elId($this->meera['staff']))->toContain(elId($this->esha['staff']))->toContain(elId($this->farah['staff']))->not->toContain(elId($this->suresh['staff']));
    $this->actingWithToken($riyaParent)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[0]['id'], 'student_id' => elId($this->riya)])
        ->assertUnprocessable()->assertJsonPath('error.code', 'ptm_not_childs_teacher');
    $this->actingWithToken($aaravParent)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[0]['id'], 'student_id' => elId($this->aarav)])->assertCreated();
    // Nor for another family's child.
    $this->actingWithToken($riyaParent)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[1]['id'], 'student_id' => elId($this->aarav)])->assertNotFound();
});

/** @return array<string, string> student name => status in that period's register */
function elStatuses(object $test, int $period): array
{
    return $test->inSchool($test->tenant, function () use ($test, $period) {
        $day = AttendanceDay::query()->where('section_id', elId($test->s11a))->where('date', '2026-12-03')->where('period', $period)->firstOrFail();
        $names = [elId($test->aarav) => 'Aarav', elId($test->kabir) => 'Kabir', elId($test->riya) => 'Riya'];
        $out = [];
        foreach ($day->statusByStudent() as $id => $status) {
            $out[$names[$id] ?? $id] = $status;
        }
        ksort($out);

        return $out;
    });
}

it('keeps the other students\' marks when an elective teacher saves a period with no timetable', function () {
    elChoose($this);
    $this->actingWithToken($this->meera['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => [elId($this->riya) => 'A']])->assertOk();
    $this->actingWithToken($this->suresh['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => [elId($this->aarav) => 'A']])->assertOk();

    expect(elStatuses($this, 2))->toBe(['Aarav' => 'A', 'Kabir' => 'P', 'Riya' => 'A']);
});

it('shows an elective teacher on leave only his takers, and keeps the mentor\'s marks when a substitute is arranged later', function () {
    $this->inSchool($this->tenant, fn () => LeaveSetupController::addStarterTypes());
    elChoose($this);
    elTimetable($this);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Kolkata'));
    $leave = $this->actingWithToken($this->suresh['user'])->postJson('/api/v1/leave-requests', ['type_code' => 'CL', 'from' => '2026-12-03', 'to' => '2026-12-03', 'reason' => 'Family wedding in Indore'])->assertCreated()->json('data.id');
    $this->actingWithToken($this->clerk['user'])->postJson("/api/v1/leave-requests/{$leave}/verify")->assertOk();
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/leave-requests/{$leave}/approve")->assertOk();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));

    // Period 2 (Sanskrit) is uncovered: Suresh, away, still sees only his own students.
    expect(elNames($this->actingWithToken($this->suresh['user'])->getJson(elRegister($this, 2))->assertOk()->json('data.students')))->toBe(['Aarav Mehta', 'Kabir Rao']);

    // The mentor marks the uncovered period for the whole section; then Esha is arranged and saves it.
    $this->actingWithToken($this->meera['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => [elId($this->riya) => 'A']])->assertOk();
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/arrangements', [
        'leave_request_id' => $leave, 'date' => '2026-12-03', 'period' => 2, 'section_id' => elId($this->s11a), 'substitute_id' => elId($this->esha['staff']),
    ])->assertCreated();
    $this->actingWithToken($this->esha['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => [elId($this->aarav) => 'A']])->assertOk();

    expect(elStatuses($this, 2))->toBe(['Aarav' => 'A', 'Kabir' => 'P', 'Riya' => 'A']);
});

it('does not break a run of missed periods at an elective the student does not take', function () {
    elChoose($this);
    elTimetable($this);
    $riyaParent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->riya)));

    // Riya misses English (1) and French (3); period 2 is Sanskrit, which she does not take.
    $this->actingWithToken($this->esha['user'])->putJson(elRegister($this, 1), ['period' => 1, 'statuses' => [elId($this->riya) => 'A']])->assertOk();
    $this->actingWithToken($this->suresh['user'])->putJson(elRegister($this, 2), ['period' => 2, 'statuses' => []])->assertOk();
    $this->actingWithToken($this->farah['user'])->putJson(elRegister($this, 3), ['period' => 3, 'statuses' => [elId($this->riya) => 'A']])->assertOk();

    $titles = $this->inSchool($this->tenant, fn () => Notification::query()->where('user_id', elId($riyaParent))->where('type', 'attendance.absent')->pluck('title')->all());
    expect($titles)->toBe(['Riya Sen is marked absent today (3 December)']);
});

it('stores electives on the enrolment, so they reset with the new year', function () {
    elChoose($this);
    $this->inSchool($this->tenant, fn () => expect(Enrolment::query()->where('student_id', elId($this->aarav))->first()->electives)->toBe([elId($this->sans)]));
});
