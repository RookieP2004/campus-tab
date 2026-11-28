<?php

namespace App\Modules\Ptm\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Ptm\Models\PtmMeeting;
use Illuminate\Support\Collection;

/**
 * Who is part of a meeting: its sections (of its classes this year), the
 * teachers of those sections (class teacher or a teaching assignment), and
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
     * The teachers of one section (class teacher first).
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
