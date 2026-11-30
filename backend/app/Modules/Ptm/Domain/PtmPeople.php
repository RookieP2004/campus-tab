<?php

namespace App\Modules\Ptm\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\People\Domain\Electives;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Ptm\Models\PtmMeeting;
use Illuminate\Support\Collection;

/**
 * Who is part of a meeting: its sections (of its classes this year), the
 * teachers of those sections (Class Mentor or a teaching assignment), and
 * the children and parents in them.
 */
class PtmPeople
{
    /**
     * @return Collection<int, Section>
     */
    public function sections(PtmMeeting $meeting): Collection
    {
        $year = AcademicYear::current();

        return $year instanceof AcademicYear
            ? Section::query()->where('year_id', (string) $year->getKey())->whereIn('class_id', $meeting->class_ids)->get()
            : collect();
    }

    /**
     * The meeting's sections a teacher teaches in.
     *
     * @return list<string> section ids
     */
    public function teacherSections(PtmMeeting $meeting, string $staffId): array
    {
        $sections = $this->sections($meeting);
        $ids = $sections->map(fn (Section $s) => (string) $s->getKey())->all();
        $year = AcademicYear::current();
        $taught = $year instanceof AcademicYear
            ? TeachingAssignment::query()->where('year_id', (string) $year->getKey())->where('teacher_id', $staffId)->whereIn('section_id', $ids)->pluck('section_id')->map(fn ($id) => (string) $id)->all()
            : [];
        $classes = $sections->filter(fn (Section $s) => $s->class_teacher_id === $staffId)->map(fn (Section $s) => (string) $s->getKey())->all();

        return array_values(array_unique([...$taught, ...$classes]));
    }

    /**
     * The teachers of one section (Class Mentor first).
     *
     * @return list<string> staff ids
     */
    public function sectionTeachers(string $sectionId): array
    {
        $section = Section::query()->find($sectionId);
        if (! $section instanceof Section) {
            return [];
        }

        return array_values(array_unique(array_filter([
            $section->class_teacher_id,
            ...TeachingAssignment::query()->where('year_id', $section->year_id)->where('section_id', $sectionId)->pluck('teacher_id')->map(fn ($id) => (string) $id)->all(),
        ])));
    }

    /**
     * The teachers of one child in their section (Class Mentor first): the
     * mentor, the teachers of compulsory subjects, and of electives only
     * those the child takes (decision 0021).
     *
     * @return list<string> staff ids
     */
    public function childTeachers(string $sectionId, string $studentId): array
    {
        $section = Section::query()->find($sectionId);
        if (! $section instanceof Section) {
            return [];
        }
        $electives = app(Electives::class);
        $taught = TeachingAssignment::query()->where('year_id', $section->year_id)->where('section_id', $sectionId)->get()
            ->filter(fn (TeachingAssignment $a) => $electives->takes($sectionId, $studentId, $a->subject_id))
            ->map(fn (TeachingAssignment $a) => (string) $a->teacher_id)->all();

        return array_values(array_unique(array_filter([$section->class_teacher_id, ...$taught])));
    }

    /**
     * The students a teacher meets in these sections: all of a section they
     * mentor or teach a compulsory subject in, else the takers of their
     * electives there.
     *
     * @param  list<string>  $sectionIds
     * @return list<string> student ids
     */
    public function studentsOf(string $staffId, array $sectionIds): array
    {
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear || $sectionIds === []) {
            return [];
        }
        $electives = app(Electives::class);
        $sections = Section::query()->whereIn('_id', $sectionIds)->get();
        $assignments = TeachingAssignment::query()->where('year_id', (string) $year->getKey())->where('teacher_id', $staffId)->whereIn('section_id', $sectionIds)->get()->groupBy('section_id');
        $whole = [];
        $some = [];
        foreach ($sections as $section) {
            $id = (string) $section->getKey();
            $mine = $assignments[$id] ?? collect();
            if ($section->class_teacher_id === $staffId || $mine->contains(fn (TeachingAssignment $a) => ! $electives->isElective($a->subject_id))) {
                $whole[] = $id;

                continue;
            }
            foreach ($mine as $a) {
                $some = [...$some, ...($electives->takers($id, $a->subject_id) ?? [])];
            }
        }
        $all = $whole === [] ? [] : Enrolment::query()->where('year_id', (string) $year->getKey())->whereIn('section_id', $whole)->pluck('student_id')->map(fn ($id) => (string) $id)->all();

        return array_values(array_unique([...$all, ...$some]));
    }

    /**
     * Parents (users) of these children.
     *
     * @param  list<string>  $studentIds
     * @return list<string> user ids
     */
    public function parentsOfStudents(array $studentIds): array
    {
        $active = Student::query()->whereIn('_id', $studentIds)->where('status', 'active')->get()->map(fn (Student $s) => (string) $s->getKey())->all();

        return $active === [] ? [] : Guardian::query()->whereIn('student_ids', $active)->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** The child's section this year, if it belongs to the meeting. */
    public function childSection(PtmMeeting $meeting, string $studentId): ?Section
    {
        $year = AcademicYear::current();
        $enrolment = $year instanceof AcademicYear ? Enrolment::query()->where('year_id', (string) $year->getKey())->where('student_id', $studentId)->first() : null;
        if (! $enrolment instanceof Enrolment) {
            return null;
        }

        return $this->sections($meeting)->first(fn (Section $s) => (string) $s->getKey() === $enrolment->section_id);
    }

    public function staffOf(User $user): ?Staff
    {
        return Staff::query()->where('user_id', (string) $user->getKey())->where('status', Staff::STATUS_ACTIVE)->first();
    }

    /**
     * Parents (users) of the children in these sections.
     *
     * @param  list<string>  $sectionIds
     * @return list<string> user ids
     */
    public function parentsOf(array $sectionIds): array
    {
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear) {
            return [];
        }
        $students = Enrolment::query()->where('year_id', (string) $year->getKey())->whereIn('section_id', $sectionIds)->pluck('student_id')->map(fn ($id) => (string) $id)->all();
        $active = Student::query()->whereIn('_id', $students)->where('status', 'active')->get()->map(fn (Student $s) => (string) $s->getKey())->all();

        return Guardian::query()->whereIn('student_ids', $active)->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }
}
