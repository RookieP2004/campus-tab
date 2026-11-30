<?php

namespace App\Modules\People\Http\Controllers;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Identity\Models\User;
use App\Modules\People\Domain\Electives;
use App\Modules\People\Domain\StudentRecords;
use App\Modules\People\Models\Student;
use App\Support\Http\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Elective subjects each student takes (decision 0021). The Clerk, the
 * Principal, the wing's Vice Principal and the section's Class Mentor set
 * them (students.edit); a subject teacher never can.
 *
 *   GET /sections/{id}/electives     students x the section's elective subjects, with each choice
 *   PUT /sections/{id}/electives     { choices: { student_id: [subject_id] } } the full list for each student sent
 *   PUT /students/{id}/electives     { subject_ids: [subject_id] } one student, in their current section
 */
class ElectivesController
{
    public function __construct(
        private readonly Electives $electives,
        private readonly StudentRecords $records,
    ) {}

    public function show(string $id): JsonResponse
    {
        $section = $this->section($id);
        Gate::authorize('setElectives', [Student::class, $section]);

        return response()->json(['data' => $this->electives->grid($section)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $section = $this->section($id);
        Gate::authorize('setElectives', [Student::class, $section]);
        $input = $request->validate([
            'choices' => ['present', 'array', 'max:200'],
            'choices.*' => ['array', 'max:20'],
            'choices.*.*' => ['string', 'max:30'],
        ]);

        /** @var array<string, list<string>> $choices */
        $choices = array_map(fn ($ids) => array_values(array_map('strval', (array) $ids)), $input['choices']);
        $changed = $this->electives->setMany($this->user($request), $section, $choices);

        return response()->json(['data' => $this->electives->grid($section), 'meta' => ['changed' => count($changed)]]);
    }

    public function student(Request $request, string $id): JsonResponse
    {
        $student = $this->records->withEnrolment(Student::query()->findOrFail($id));
        $sectionId = $student->currentEnrolment?->section_id;
        $section = $sectionId === null ? null : Section::query()->find($sectionId);
        if (! $section instanceof Section) {
            throw new ApiException('student_not_in_section', 'This student is not in a section this year.', 422);
        }
        Gate::authorize('setElectives', [Student::class, $section]);
        $input = $request->validate([
            'subject_ids' => ['present', 'array', 'max:20'],
            'subject_ids.*' => ['string', 'max:30'],
        ]);

        $this->electives->set($this->user($request), $student, $section, array_values(array_map('strval', $input['subject_ids'])));
        $student = $this->records->withEnrolment(Student::query()->findOrFail($id));

        return response()->json(['data' => self::summary($this->electives, $student, $this->user($request))]);
    }

    /**
     * What the profile shows: the section's electives, the ones chosen, and
     * whether this person may change them.
     *
     * @return array{offered: list<array{id: string, code: string, name: string}>, chosen: list<string>, can_set: bool}|null
     */
    public static function summary(Electives $electives, Student $student, User $user): ?array
    {
        $sectionId = $student->currentEnrolment?->section_id;
        $section = $sectionId === null ? null : Section::query()->find($sectionId);
        if (! $section instanceof Section) {
            return null;
        }
        $offered = $electives->offeredSubjects($section);
        $chosen = array_values(array_intersect(array_map('strval', (array) ($student->currentEnrolment->electives ?? [])), array_column($offered, 'id')));

        return ['offered' => $offered, 'chosen' => $chosen, 'can_set' => $electives->maySet($user, $section)];
    }

    private function section(string $id): Section
    {
        return Section::query()->find($id) ?? throw new ApiException('not_found', 'The record was not found.', 404);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }
}
