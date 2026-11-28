<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\Identity\Domain\Scopes\AccessSubject;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;

/**
 * A section as something to check access against: its id (class scope and
 * the subject scope of anyone teaching in it), its wing (a Vice
 * Principal), its students (a parent's "child" scope) and their own
 * sign-in accounts (a student's "own" scope). The students are looked up
 * only when a child or own scope asks.
 */
class SectionSubject implements AccessSubject
{
    /** @var array{student_ids: list<string>, owner_ids: list<string>}|null */
    private ?array $people = null;

    public function __construct(
        public readonly string $sectionId,
        public readonly ?string $wing,
        private readonly bool $withPeople = false,
    ) {}

    public function accessFacts(): array
    {
        $facts = ['section_id' => $this->sectionId, 'wing' => $this->wing];

        return $this->withPeople ? $facts + $this->people() : $facts;
    }

    /**
     * @return array{student_ids: list<string>, owner_ids: list<string>}
     */
    private function people(): array
    {
        if ($this->people !== null) {
            return $this->people;
        }

        $year = AcademicYear::current();
        $ids = $year instanceof AcademicYear
            ? Enrolment::query()->where('year_id', (string) $year->getKey())->where('section_id', $this->sectionId)->pluck('student_id')->map(fn ($id) => (string) $id)->values()->all()
            : [];
        $owners = Student::query()->whereIn('_id', $ids)->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (string) $id)->values()->all();

        return $this->people = ['student_ids' => $ids, 'owner_ids' => $owners];
    }
}
