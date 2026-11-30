<?php

namespace App\Modules\AcademicStructure\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\People\Models\Staff;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * One teacher's classes and subjects in the current year, set from the
 * staff screens (Add staff, the staff profile, a Clerk's draft):
 *
 *   class_mentor_section_id  the section they are Class Mentor of (Section.class_teacher_id), or null
 *   teaching                 subject-section pairs (TeachingAssignment records)
 *
 * Nothing is stored twice: applying writes the same Section and
 * TeachingAssignment records School setup edits, through Structure::assign
 * (one teacher per subject-section, so a pair that has someone moves to
 * this teacher). A Clerk's draft keeps the allocation on the draft
 * (Staff.proposed_allocation) until the Principal approves it.
 *
 * preview() checks every section and subject still exists in the current
 * year and says whom each choice replaces, so the screen can show "This
 * replaces <name>" before saving; it is checked again when applied.
 */
class TeacherAllocations
{
    public function __construct(private readonly Structure $structure) {}

    /**
     * @param  array<string, mixed>|null  $input
     * @return array{class_mentor_section_id: string|null, teaching: list<array{section_id: string, subject_id: string}>}
     */
    public static function normalise(?array $input): array
    {
        $mentor = $input['class_mentor_section_id'] ?? null;
        $teaching = [];

        foreach ((array) ($input['teaching'] ?? []) as $pair) {
            $section = is_array($pair) ? (string) ($pair['section_id'] ?? '') : '';
            $subject = is_array($pair) ? (string) ($pair['subject_id'] ?? '') : '';

            if ($section !== '' && $subject !== '') {
                $teaching[$section.':'.$subject] = ['section_id' => $section, 'subject_id' => $subject];
            }
        }

        return [
            'class_mentor_section_id' => is_string($mentor) && $mentor !== '' ? $mentor : null,
            'teaching' => array_values($teaching),
        ];
    }

    /**
     * @param  array{class_mentor_section_id: string|null, teaching: list<array{section_id: string, subject_id: string}>}|null  $allocation
     */
    public static function isEmpty(?array $allocation): bool
    {
        return $allocation === null || ($allocation['class_mentor_section_id'] === null && $allocation['teaching'] === []);
    }

    /**
     * The validation rules for an "allocation" object in a request.
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $key = 'allocation'): array
    {
        return [
            $key => ['sometimes', 'nullable', 'array'],
            $key.'.class_mentor_section_id' => ['nullable', 'string', 'max:30'],
            $key.'.teaching' => ['sometimes', 'array', 'max:60'],
            $key.'.teaching.*.section_id' => ['required', 'string', 'max:30'],
            $key.'.teaching.*.subject_id' => ['required', 'string', 'max:30'],
        ];
    }

    /**
     * What applying would do, with whom each choice replaces. With a staff
     * id, also what this teacher would lose when the allocation is set
     * exactly (the profile screen).
     *
     * @param  array{class_mentor_section_id: string|null, teaching: list<array{section_id: string, subject_id: string}>}  $allocation
     * @return array<string, mixed>
     */
    public function preview(array $allocation, ?string $staffId = null, bool $exact = false): array
    {
        $year = $this->structure->year();
        $yearId = (string) $year->getKey();
        $problems = [];

        $sectionIds = array_values(array_unique(array_filter([$allocation['class_mentor_section_id'], ...array_column($allocation['teaching'], 'section_id')])));
        $sections = Section::query()->where('year_id', $yearId)->whereIn('_id', $sectionIds)->get()->keyBy(fn (Section $s) => (string) $s->getKey());
        $subjects = Subject::query()->whereIn('_id', array_values(array_unique(array_column($allocation['teaching'], 'subject_id'))))->get()->keyBy(fn (Subject $s) => (string) $s->getKey());
        $existing = TeachingAssignment::query()->whereIn('section_id', $sectionIds)->get()
            ->keyBy(fn (TeachingAssignment $a) => $a->section_id.':'.$a->subject_id);

        $names = $this->names([
            ...$sections->pluck('class_teacher_id')->all(),
            ...$existing->pluck('teacher_id')->all(),
        ]);
        $replaces = fn (?string $teacherId) => is_string($teacherId) && $teacherId !== $staffId
            ? ['id' => $teacherId, 'name' => $names[$teacherId] ?? null]
            : null;

        $mentor = null;
        if ($allocation['class_mentor_section_id'] !== null) {
            $section = $sections[$allocation['class_mentor_section_id']] ?? null;

            if (! $section instanceof Section) {
                $problems[] = ['code' => 'section_not_found', 'field' => 'class_mentor_section_id', 'message' => 'The Class Mentor section is no longer in the current year. Choose another.'];
            }

            $mentor = [
                'section_id' => $allocation['class_mentor_section_id'],
                'section_label' => $section?->label,
                'replaces' => $replaces($section?->class_teacher_id),
            ];
        }

        $teaching = [];
        foreach ($allocation['teaching'] as $i => $pair) {
            $section = $sections[$pair['section_id']] ?? null;
            $subject = $subjects[$pair['subject_id']] ?? null;

            if (! $section instanceof Section) {
                $problems[] = ['code' => 'section_not_found', 'field' => "teaching.{$i}.section_id", 'message' => 'A section is no longer in the current year. Choose another.'];
            }
            if (! $subject instanceof Subject) {
                $problems[] = ['code' => 'subject_not_found', 'field' => "teaching.{$i}.subject_id", 'message' => 'A subject no longer exists. Choose another.'];
            }

            $teaching[] = [
                'section_id' => $pair['section_id'],
                'section_label' => $section?->label,
                'subject_id' => $pair['subject_id'],
                'subject_name' => $subject?->name,
                'replaces' => $replaces(($existing[$pair['section_id'].':'.$pair['subject_id']] ?? null)?->teacher_id),
            ];
        }

        $removes = ['class_mentor_of' => [], 'teaching' => []];
        if ($exact && is_string($staffId)) {
            $removes = $this->removals($year, $staffId, $allocation);
        }

        return ['class_mentor' => $mentor, 'teaching' => $teaching, 'removes' => $removes, 'problems' => $problems];
    }

    /**
     * Refuses an allocation whose sections or subjects are gone.
     *
     * @param  array<string, mixed>  $preview
     */
    public static function assertValid(array $preview): void
    {
        if (($preview['problems'] ?? []) !== []) {
            throw new ApiException('allocation_invalid', $preview['problems'][0]['message'], 422, ['problems' => $preview['problems'], 'preview' => $preview]);
        }
    }

    /**
     * Checks and applies in one transaction.
     *
     * @param  array{class_mentor_section_id: string|null, teaching: list<array{section_id: string, subject_id: string}>}  $allocation
     */
    public function apply(string $staffId, array $allocation, bool $exact = false): void
    {
        self::assertValid($this->preview($allocation, $staffId));

        DB::connection('mongodb')->transaction(fn () => $this->write($staffId, $allocation, $exact), 3);
    }

    /**
     * Writes the allocation. The caller holds the transaction and has
     * checked it (preview + assertValid). $exact: the teacher's current-year
     * classes and subjects become exactly these (the profile screen);
     * otherwise they are only added (a new teacher has none).
     *
     * @param  array{class_mentor_section_id: string|null, teaching: list<array{section_id: string, subject_id: string}>}  $allocation
     */
    public function write(string $staffId, array $allocation, bool $exact): void
    {
        $year = $this->structure->year();
        $this->structure->assertTeacher($staffId);

        if ($exact) {
            $removes = $this->removals($year, $staffId, $allocation);

            foreach (Section::query()->whereIn('_id', array_column($removes['class_mentor_of'], 'section_id'))->get() as $section) {
                $section->fill(['class_teacher_id' => null])->save();
            }

            TeachingAssignment::query()->whereIn('_id', array_column($removes['teaching'], 'id'))->get()->each->delete();
        }

        if ($allocation['class_mentor_section_id'] !== null) {
            $section = Section::query()->where('year_id', (string) $year->getKey())->findOrFail($allocation['class_mentor_section_id']);

            if ($section->class_teacher_id !== $staffId) {
                $section->fill(['class_teacher_id' => $staffId])->save();
            }
        }

        foreach ($allocation['teaching'] as $pair) {
            $this->structure->assign($pair['section_id'], $pair['subject_id'], $staffId);
        }
    }

    /**
     * The teacher's classes and subjects in the current year, as an allocation.
     *
     * @return array{class_mentor_section_id: string|null, class_mentor_of: list<string>, teaching: list<array{section_id: string, subject_id: string}>}
     */
    public function current(string $staffId): array
    {
        $year = AcademicYear::current();

        if (! $year instanceof AcademicYear) {
            return ['class_mentor_section_id' => null, 'class_mentor_of' => [], 'teaching' => []];
        }

        $yearId = (string) $year->getKey();
        $mentorOf = Section::query()->where('year_id', $yearId)->where('class_teacher_id', $staffId)->orderBy('label')->get()
            ->map(fn (Section $s) => (string) $s->getKey())->values()->all();
        $teaching = TeachingAssignment::query()->where('year_id', $yearId)->where('teacher_id', $staffId)->get()
            ->map(fn (TeachingAssignment $a) => ['section_id' => $a->section_id, 'subject_id' => $a->subject_id])->values()->all();

        return ['class_mentor_section_id' => $mentorOf[0] ?? null, 'class_mentor_of' => $mentorOf, 'teaching' => $teaching];
    }

    /**
     * @param  array{class_mentor_section_id: string|null, teaching: list<array{section_id: string, subject_id: string}>}  $allocation
     * @return array{class_mentor_of: list<array{section_id: string, section_label: string}>, teaching: list<array{id: string, section_id: string, subject_id: string}>}
     */
    private function removals(AcademicYear $year, string $staffId, array $allocation): array
    {
        $yearId = (string) $year->getKey();
        $keep = array_flip(array_map(fn (array $p) => $p['section_id'].':'.$p['subject_id'], $allocation['teaching']));

        $mentorOf = Section::query()->where('year_id', $yearId)->where('class_teacher_id', $staffId)->get()
            ->reject(fn (Section $s) => (string) $s->getKey() === $allocation['class_mentor_section_id'])
            ->map(fn (Section $s) => ['section_id' => (string) $s->getKey(), 'section_label' => $s->label])->values()->all();

        $teaching = TeachingAssignment::query()->where('year_id', $yearId)->where('teacher_id', $staffId)->get()
            ->reject(fn (TeachingAssignment $a) => isset($keep[$a->section_id.':'.$a->subject_id]))
            ->map(fn (TeachingAssignment $a) => ['id' => (string) $a->getKey(), 'section_id' => $a->section_id, 'subject_id' => $a->subject_id])->values()->all();

        return ['class_mentor_of' => $mentorOf, 'teaching' => $teaching];
    }

    /**
     * @param  list<mixed>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));

        return $ids === [] ? [] : Staff::query()->whereIn('_id', $ids)->get()
            ->mapWithKeys(fn (Staff $s) => [(string) $s->getKey() => $s->name])->all();
    }
}
