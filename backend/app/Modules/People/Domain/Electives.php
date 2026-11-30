<?php

namespace App\Modules\People\Domain;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Domain\Scopes\AccessSubject;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Elective subjects and who takes them (decision 0021).
 *
 *  - A subject is elective school-wide (Subject.elective, set under
 *    Academic structure). It is offered in a section when it has a
 *    teaching assignment there this year.
 *  - Each student's choices live on their enrolment (electives: subject
 *    ids), so they reset with the new year.
 *  - A compulsory subject is taken by the whole section; an elective only
 *    by the students who chose it. Its teacher's student list, markbook,
 *    period register, results and report-card rows hold only those
 *    students. Nobody chosen yet means nobody, never "everyone".
 *  - The Clerk, the Principal (school scope), the wing's Vice Principal and
 *    the section's Class Mentor set them (students.edit). Every change is
 *    audited on the enrolment.
 *
 * Request-scoped: worked out once per request and forgotten whenever a
 * subject, teaching assignment or enrolment changes.
 */
class Electives
{
    /** @var list<string>|null */
    private ?array $electiveIds = null;

    /** @var array<string, list<string>> section id => elective subject ids offered there */
    private array $offered = [];

    /** @var array<string, array<string, list<string>>> section id => student id => chosen elective ids */
    private array $choices = [];

    public function __construct(private readonly AccessControl $access) {}

    public function flush(): void
    {
        $this->electiveIds = null;
        $this->offered = [];
        $this->choices = [];
    }

    /**
     * The school's elective subjects.
     *
     * @return list<string>
     */
    public function electiveSubjectIds(): array
    {
        return $this->electiveIds ??= Subject::query()->where('elective', true)->get()->map(fn (Subject $s) => (string) $s->getKey())->values()->all();
    }

    public function isElective(string $subjectId): bool
    {
        return in_array($subjectId, $this->electiveSubjectIds(), true);
    }

    /**
     * The elective subjects taught in a section (a teaching assignment there).
     *
     * @return list<string>
     */
    public function offeredIn(Section $section): array
    {
        $id = (string) $section->getKey();

        return $this->offered[$id] ??= array_values(array_intersect(
            TeachingAssignment::query()->where('year_id', $section->year_id)->where('section_id', $id)->pluck('subject_id')->map(fn ($s) => (string) $s)->unique()->values()->all(),
            $this->electiveSubjectIds(),
        ));
    }

    /**
     * Each enrolled student's chosen electives in a section.
     *
     * @return array<string, list<string>> student id => subject ids
     */
    public function choices(string $sectionId): array
    {
        if (! isset($this->choices[$sectionId])) {
            $out = [];
            foreach (Enrolment::query()->where('section_id', $sectionId)->get() as $enrolment) {
                $out[(string) $enrolment->student_id] = array_values(array_map('strval', (array) ($enrolment->electives ?? [])));
            }
            $this->choices[$sectionId] = $out;
        }

        return $this->choices[$sectionId];
    }

    /**
     * The students of a section who take a subject: null when the subject is
     * compulsory (the whole section takes it).
     *
     * @return list<string>|null
     */
    public function takers(string $sectionId, string $subjectId): ?array
    {
        if (! $this->isElective($subjectId)) {
            return null;
        }

        $out = [];
        foreach ($this->choices($sectionId) as $studentId => $chosen) {
            if (in_array($subjectId, $chosen, true)) {
                $out[] = (string) $studentId;
            }
        }

        return $out;
    }

    /** Does this student (in this section) take this subject? Compulsory subjects: always. */
    public function takes(string $sectionId, string $studentId, string $subjectId): bool
    {
        $takers = $this->takers($sectionId, $subjectId);

        return $takers === null || in_array($studentId, $takers, true);
    }

    /**
     * "<section_id>:<subject_id>" of the electives on an enrolment (the
     * student's facts for the subject scope).
     *
     * @return list<string>
     */
    public static function keysOf(?Enrolment $enrolment): array
    {
        if (! $enrolment instanceof Enrolment) {
            return [];
        }

        return array_values(array_map(fn ($subject) => $enrolment->section_id.':'.$subject, (array) ($enrolment->electives ?? [])));
    }

    /**
     * The students a person reaches through an ability:
     *
     *   all       school scope: every student
     *   sections  whole sections: their wing (wing scope), their own
     *             sections (class scope), sections where they teach a
     *             compulsory subject (subject scope)
     *   partial   section id => students, for sections where they teach
     *             only electives: the students who take them
     *
     * @return array{all: bool, sections: list<string>, partial: array<string, list<string>>}
     */
    public function reach(User $user, string $ability): array
    {
        $scopes = $this->access->scopesFor($user, $ability);

        if (in_array('school', $scopes, true)) {
            return ['all' => true, 'sections' => [], 'partial' => []];
        }

        $mine = $user->accessScope();
        $sections = [];
        $partial = [];

        if (in_array('wing', $scopes, true) && $mine['wings'] !== []) {
            $sections = Section::query()->whereIn('wing', $mine['wings'])->get()->map(fn (Section $s) => (string) $s->getKey())->all();
        }
        if (in_array('class', $scopes, true)) {
            $sections = [...$sections, ...$mine['class_sections']];
        }
        if (in_array('subject', $scopes, true)) {
            foreach ($mine['subject_sections'] as $key) {
                [$section, $subject] = array_pad(explode(':', $key, 2), 2, '');
                $takers = $this->takers($section, $subject);
                if ($takers === null) {
                    $sections[] = $section;
                } else {
                    $partial[$section] = [...($partial[$section] ?? []), ...$takers];
                }
            }
        }

        $sections = array_values(array_unique(array_filter($sections)));
        foreach ($sections as $section) {
            unset($partial[$section]);
        }

        return [
            'all' => false,
            'sections' => $sections,
            'partial' => array_map(fn (array $ids) => array_values(array_unique($ids)), $partial),
        ];
    }

    /**
     * Of one section, the students this person reaches: null when they
     * reach the whole section, else the list (possibly empty).
     *
     * @return list<string>|null
     */
    public function only(User $user, string $ability, string $sectionId): ?array
    {
        $reach = $this->reach($user, $ability);

        if ($reach['all'] || in_array($sectionId, $reach['sections'], true)) {
            return null;
        }

        return $reach['partial'][$sectionId] ?? [];
    }

    /** May this person set electives in the section? students.edit at school, its wing or its class. */
    public function maySet(User $user, Section $section): bool
    {
        return $this->access->allows($user, 'students.edit', self::probe($section));
    }

    /**
     * The section's electives screen: the elective subjects offered there
     * and each student's choices.
     *
     * @return array{section: array{id: string, label: string}, subjects: list<array{id: string, code: string, name: string}>, students: list<array{id: string, name: string, roll_no: int|null, admission_no: string, electives: list<string>}>}
     */
    public function grid(Section $section): array
    {
        $offered = $this->offeredIn($section);
        $enrolments = Enrolment::query()->where('year_id', $section->year_id)->where('section_id', (string) $section->getKey())->get()->keyBy(fn (Enrolment $e) => (string) $e->student_id);
        $students = Student::query()->whereIn('_id', $enrolments->keys()->all())->where('status', 'active')->get()
            ->map(fn (Student $s) => [
                'id' => (string) $s->getKey(),
                'name' => $s->name,
                'roll_no' => $enrolments[(string) $s->getKey()]->roll_no ?? null,
                'admission_no' => $s->admission_no,
                'electives' => array_values(array_intersect(array_map('strval', (array) ($enrolments[(string) $s->getKey()]->electives ?? [])), $offered)),
            ])->sortBy([['roll_no', 'asc'], ['name', 'asc']])->values()->all();

        return [
            'section' => ['id' => (string) $section->getKey(), 'label' => $section->label],
            'subjects' => $this->offeredSubjects($section),
            'students' => $students,
        ];
    }

    /**
     * @return list<array{id: string, code: string, name: string}>
     */
    public function offeredSubjects(Section $section): array
    {
        return Subject::query()->whereIn('_id', $this->offeredIn($section))->orderBy('name')->get()
            ->map(fn (Subject $s) => ['id' => (string) $s->getKey(), 'code' => $s->code, 'name' => $s->name])->values()->all();
    }

    /**
     * Sets one student's electives in their current section.
     *
     * @param  list<string>  $subjectIds
     */
    public function set(User $actor, Student $student, Section $section, array $subjectIds): void
    {
        $this->setMany($actor, $section, [(string) $student->getKey() => $subjectIds]);
    }

    /**
     * Sets the electives of several students of a section at once.
     *
     * @param  array<string, list<string>>  $choices  student id => subject ids (the full new list)
     * @return list<Enrolment> the enrolments changed
     */
    public function setMany(User $actor, Section $section, array $choices): array
    {
        if (! $this->maySet($actor, $section)) {
            throw new ApiException('permission_denied', 'Only the office or the section\'s Class Mentor can set electives.', 403);
        }

        $offered = $this->offeredIn($section);
        $enrolments = Enrolment::query()->where('year_id', $section->year_id)->where('section_id', (string) $section->getKey())
            ->whereIn('student_id', array_map('strval', array_keys($choices)))->get()->keyBy(fn (Enrolment $e) => (string) $e->student_id);

        foreach ($choices as $studentId => $subjects) {
            if (! isset($enrolments[(string) $studentId])) {
                throw new ApiException('student_not_in_section', 'One of the students is not in this section.', 422, ['student_id' => (string) $studentId]);
            }
            foreach ($subjects as $subject) {
                if (! in_array($subject, $offered, true)) {
                    throw new ApiException('elective_not_offered', 'Choose only elective subjects taught in this section.', 422, ['subject_id' => $subject]);
                }
            }
        }

        $changed = DB::connection('mongodb')->transaction(function () use ($choices, $enrolments): array {
            $changed = [];
            foreach ($choices as $studentId => $subjects) {
                $enrolment = $enrolments[(string) $studentId];
                $new = array_values(array_unique(array_map('strval', $subjects)));
                sort($new);
                $old = array_values(array_map('strval', (array) ($enrolment->electives ?? [])));
                sort($old);
                if ($new === $old) {
                    continue;
                }
                $enrolment->fill(['electives' => $new])->save();
                $changed[] = $enrolment;
            }

            return $changed;
        });

        $this->flush();

        return $changed;
    }

    public static function probe(Section $section): AccessSubject
    {
        return new class($section) implements AccessSubject
        {
            public function __construct(private readonly Section $section) {}

            public function accessFacts(): array
            {
                return ['section_id' => (string) $this->section->getKey(), 'wing' => $this->section->wing];
            }
        };
    }
}
