<?php

use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\Identity\Domain\Role;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\Reports\Models\ReportCard;
use Carbon\CarbonImmutable;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Who reaches which report card (decision 0021). 11-A takes English (Esha)
| and chooses Sanskrit (Suresh) or French. Aarav and Kabir take Sanskrit,
| Riya French. Meera is 11-A's Class Mentor. A subject teacher's view of a
| card is cut to their own subjects, so they get no link to the whole PDF;
| and the section list counts only the cards they may open.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('REACH-BPL', ['modules' => ['attendance', 'assessment', 'reports']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->year = $this->currentYear($this->tenant);
    $this->s11a = $this->makeClass($this->tenant, '11', ['A'], 'senior')['A'];
    $this->eng = $this->makeSubject($this->tenant, 'ENG', 'English');
    $this->sans = reachElective($this, 'SANS', 'Sanskrit');
    $this->fren = reachElective($this, 'FREN', 'French');
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->meera = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->esha = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->suresh = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->makeClassTeacher($this->tenant, $this->s11a, $this->meera['staff']);
    $this->assignTeacher($this->tenant, $this->s11a, $this->eng, $this->esha['staff']);
    $this->assignTeacher($this->tenant, $this->s11a, $this->sans, $this->suresh['staff']);
    $this->assignTeacher($this->tenant, $this->s11a, $this->fren, $this->staffMember($this->tenant, Role::SubjectTeacher)['staff']);
    $this->aarav = $this->enrol($this->tenant, $this->s11a, 'Aarav Mehta');
    $this->kabir = $this->enrol($this->tenant, $this->s11a, 'Kabir Rao');
    $this->riya = $this->enrol($this->tenant, $this->s11a, 'Riya Sen');

    $this->actingWithToken($this->meera['user'])->putJson('/api/v1/sections/'.reachId($this->s11a).'/electives', ['choices' => [
        reachId($this->aarav) => [reachId($this->sans)],
        reachId($this->kabir) => [reachId($this->sans)],
        reachId($this->riya) => [reachId($this->fren)],
    ]])->assertOk();

    // Aarav's card is published (with a PDF); Kabir's and Riya's are drafts.
    $this->cards = $this->inSchool($this->tenant, function () {
        $out = [];
        foreach ([[$this->aarav, $this->sans], [$this->kabir, $this->sans], [$this->riya, $this->fren]] as [$student, $elective]) {
            $published = $student === $this->aarav;
            $out[$student->name] = ReportCard::create([
                'year_id' => reachId($this->year), 'year_name' => '2026-27', 'student_id' => reachId($student), 'student_name' => $student->name,
                'section_id' => reachId($this->s11a), 'section_label' => $this->s11a->label, 'wing' => 'senior', 'template_id' => 'tpl', 'scheme_id' => 'sch',
                'version' => 1, 'status' => $published ? ReportCard::PUBLISHED : ReportCard::DRAFT,
                'snapshot' => ['subjects' => [
                    ['subject_id' => reachId($this->eng), 'subject' => 'English', 'terms' => [], 'percent' => '75', 'grade' => 'B1', 'passed' => true, 'grace' => null],
                    ['subject_id' => reachId($elective), 'subject' => $elective->name, 'terms' => [], 'percent' => '75', 'grade' => 'B1', 'passed' => true, 'grace' => null],
                ], 'overall' => ['percent' => '75', 'grade' => 'B1', 'result' => 'pass']],
                'remarks' => [], 'co_scholastic' => [], 'history' => [],
                'pdf' => $published ? ['path' => 'tenants/x/report-cards/aarav.pdf'] : null,
            ]);
        }

        return $out;
    });
});

afterEach(fn () => CarbonImmutable::setTestNow());

function reachElective(object $test, string $code, string $name): Subject
{
    $subject = $test->makeSubject($test->tenant, $code, $name);
    $test->inSchool($test->tenant, fn () => $subject->forceFill(['elective' => true])->save());

    return $subject;
}

function reachId(object $model): string
{
    return (string) $model->getKey();
}

it('gives a link to the whole PDF only to those who see the whole card, never to a subject teacher', function () {
    $aarav = reachId($this->cards['Aarav Mehta']);

    // Suresh (Sanskrit) and Esha (English) see the card cut to their subject: no download, no link.
    foreach ([$this->suresh, $this->esha] as $teacher) {
        $this->actingWithToken($teacher['user'])->postJson("/api/v1/report-cards/{$aarav}/link")->assertForbidden();
        $this->actingWithToken($teacher['user'])->getJson("/api/v1/report-cards/{$aarav}")->assertOk()
            ->assertJsonPath('data.can.download', false)->assertJsonMissingPath('data.snapshot.overall');
    }

    // The Class Mentor, the Principal and the family still get it.
    $parent = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->aarav)));
    foreach ([$this->meera['user'], $this->principal['user'], $parent] as $user) {
        $this->actingWithToken($user)->getJson("/api/v1/report-cards/{$aarav}")->assertOk()->assertJsonPath('data.can.download', true);
        $this->actingWithToken($user)->postJson("/api/v1/report-cards/{$aarav}/link")->assertOk()->assertJsonStructure(['data' => ['url']]);
    }
});

it('counts in the section list only the cards an elective teacher may open', function () {
    $row = fn (object $user) => collect($this->actingWithToken($user)->getJson('/api/v1/report-cards/sections')->assertOk()->json('data'))->firstWhere('id', reachId($this->s11a));

    // Suresh may open Aarav's (published) and Kabir's (draft) cards, not Riya's.
    expect($row($this->suresh['user'])['counts'])->toEqual(['published' => 1, 'draft' => 1])
        ->and($row($this->meera['user'])['counts'])->toEqual(['published' => 1, 'draft' => 2]);
});
