<?php

namespace App\Modules\ExamSchedule\Domain;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Assessment\Models\Assessment;
use App\Modules\Assessment\Models\Paper;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\ExamSchedule\Models\ExamSlot;
use App\Modules\ExamSchedule\Models\InvigilationDuty;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\TimetableSettings;
use App\Support\Http\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The date sheet of an exam (Phase 6), class by class: for each subject the
 * date and time, and the room of each section's paper.
 *
 * Saving refuses:
 *  - a section with two papers at the same time (date_sheet_clash, kind
 *    "section"), across every exam,
 *  - a room with two papers at the same time (kind "room"),
 *  - a date outside the exam's dates,
 *  - moving a paper that already has invigilators (remove them first).
 * Publishing a class's sheet shows it to its students and parents and
 * tells them (generic text).
 */
class DateSheets
{
    public function __construct(private readonly Notifier $notifier) {}

    /**
     * Papers of the exam in the class's sections.
     *
     * @return Collection<int, Paper>
     */
    public function papers(Assessment $exam, string $classId): Collection
    {
        $sections = Section::query()->where('class_id', $classId)->get()->map(fn (Section $s) => (string) $s->getKey())->all();

        return Paper::query()->where('assessment_id', (string) $exam->getKey())->whereIn('section_id', $sections)->orderBy('subject_name')->orderBy('section_label')->get();
    }

    /**
     * @return array{rows: list<array<string, mixed>>, published: bool}
     */
    public function sheet(Assessment $exam, string $classId): array
    {
        $papers = $this->papers($exam, $classId);
        $slots = ExamSlot::query()->whereIn('paper_id', $papers->map(fn (Paper $p) => (string) $p->getKey())->all())->get()->keyBy('paper_id');
        $duties = InvigilationDuty::query()->whereIn('exam_slot_id', $slots->map(fn (ExamSlot $s) => (string) $s->getKey())->values()->all())->where('active', true)->get()->groupBy('exam_slot_id');

        $rows = [];
        foreach ($papers->groupBy('subject_id') as $subjectId => $group) {
            $first = $slots[(string) $group->first()?->getKey()] ?? null;
            $rows[] = [
                'subject_id' => (string) $subjectId, 'subject' => $group->first()?->subject_name,
                'date' => $first?->date, 'starts' => $first?->starts, 'ends' => $first?->ends,
                'papers' => $group->map(function (Paper $p) use ($slots, $duties) {
                    $slot = $slots[(string) $p->getKey()] ?? null;

                    return [
                        'paper_id' => (string) $p->getKey(), 'section_id' => $p->section_id, 'section' => $p->section_label, 'room' => $slot?->room,
                        'slot_id' => $slot !== null ? (string) $slot->getKey() : null,
                        'invigilators' => $slot !== null ? collect($duties[(string) $slot->getKey()] ?? [])->map(fn (InvigilationDuty $d) => ['id' => (string) $d->getKey(), 'teacher_id' => $d->teacher_id, 'name' => $d->teacher_name])->values()->all() : [],
                    ];
                })->values()->all(),
            ];
        }
        usort($rows, fn ($a, $b) => [(string) $a['date'], (string) $a['starts'], $a['subject']] <=> [(string) $b['date'], (string) $b['starts'], $b['subject']]);

        // Published once, a class's sheet stays visible; a paper added later shows as "not scheduled yet".
        return ['rows' => $rows, 'published' => $slots->contains(fn (ExamSlot $s) => $s->published_at !== null)];
    }

    /**
     * @param  list<array{subject_id: string, date: string, starts: string, ends: string, rooms?: array<string, string|null>}>  $rows
     */
    public function save(Tenant $tenant, Assessment $exam, string $classId, array $rows): void
    {
        $papers = $this->papers($exam, $classId)->groupBy('subject_id');
        $candidates = [];

        foreach ($rows as $i => $row) {
            $group = $papers[$row['subject_id']] ?? null;
            if ($group === null) {
                throw new ApiException('date_sheet_subject_unknown', 'That subject is not part of this exam for this class.', 422, ['row' => $i]);
            }
            if ($row['date'] < $exam->from || $row['date'] > $exam->to) {
                throw new ApiException('date_sheet_outside_exam', "Papers must be between {$exam->from} and {$exam->to}.", 422, ['row' => $i]);
            }
            if ($row['ends'] <= $row['starts']) {
                throw new ApiException('date_sheet_times_invalid', 'A paper must end after it starts.', 422, ['row' => $i]);
            }
            foreach ($group as $paper) {
                $room = trim((string) ($row['rooms'][$paper->section_id] ?? ''));
                $candidates[(string) $paper->getKey()] = [
                    'paper' => $paper, 'date' => $row['date'], 'starts' => $row['starts'], 'ends' => $row['ends'], 'room' => $room === '' ? null : mb_substr($room, 0, 30),
                ];
            }
        }

        $wasPublished = ExamSlot::query()->where('assessment_id', (string) $exam->getKey())->where('class_id', $classId)->whereNotNull('published_at')->exists();

        $changed = DB::connection('mongodb')->transaction(function () use ($exam, $classId, $candidates, $wasPublished): bool {
            $changed = false;
            $this->assertNoClash($candidates);
            foreach ($candidates as $paperId => $c) {
                $existing = ExamSlot::query()->where('paper_id', $paperId)->first();
                $moved = $existing instanceof ExamSlot && ($existing->date !== $c['date'] || $existing->starts !== $c['starts'] || $existing->ends !== $c['ends'] || $existing->room !== $c['room']);
                if ($moved && InvigilationDuty::query()->where('exam_slot_id', (string) $existing->getKey())->where('active', true)->exists()) {
                    throw new ApiException('date_sheet_has_duties', "{$c['paper']->subject_name} for {$c['paper']->section_label} already has invigilators. Remove them before moving the paper.", 409);
                }
                $values = [
                    'assessment_id' => (string) $exam->getKey(), 'assessment_name' => $exam->name, 'paper_id' => $paperId, 'class_id' => $classId,
                    'section_id' => $c['paper']->section_id, 'section_label' => $c['paper']->section_label, 'wing' => $c['paper']->wing,
                    'subject_id' => $c['paper']->subject_id, 'subject_name' => $c['paper']->subject_name,
                    'date' => $c['date'], 'starts' => $c['starts'], 'ends' => $c['ends'], 'room' => $c['room'],
                    // A paper added to a published sheet is published with it.
                    'published_at' => $existing->published_at ?? ($wasPublished ? now() : null),
                ];
                $changed = $changed || $moved || ! $existing instanceof ExamSlot;
                $existing instanceof ExamSlot ? $existing->fill($values)->save() : ExamSlot::create($values);
            }

            return $changed;
        }, 5);

        // Families already saw this sheet: tell them it changed (no details).
        if ($wasPublished && $changed) {
            $this->tellFamilies($tenant, $exam, $this->papers($exam, $classId), 'An exam date sheet has changed');
        }
    }

    public function publish(Tenant $tenant, Assessment $exam, string $classId): void
    {
        $papers = $this->papers($exam, $classId);
        $slots = ExamSlot::query()->whereIn('paper_id', $papers->map(fn (Paper $p) => (string) $p->getKey())->all())->get();
        if ($papers->isEmpty() || $slots->count() !== $papers->count()) {
            throw new ApiException('date_sheet_incomplete', 'Give every paper a date and time before publishing.', 422);
        }
        foreach ($slots->whereNull('published_at') as $slot) {
            $slot->fill(['published_at' => now()])->save();
        }

        $this->tellFamilies($tenant, $exam, $papers, 'An exam date sheet was published');
    }

    /**
     * @param  Collection<int, Paper>  $papers
     */
    private function tellFamilies(Tenant $tenant, Assessment $exam, Collection $papers, string $title): void
    {
        $sections = $papers->pluck('section_id')->unique()->values()->all();
        $studentIds = Enrolment::query()->whereIn('section_id', $sections)->pluck('student_id')->map(fn ($id) => (string) $id)->all();
        $userIds = [
            ...Student::query()->whereIn('_id', $studentIds)->whereNotNull('user_id')->pluck('user_id')->all(),
            ...Guardian::query()->whereIn('student_ids', $studentIds)->whereNotNull('user_id')->pluck('user_id')->all(),
        ];
        $this->notifier->notify($tenant, User::query()->whereIn('_id', array_values(array_unique(array_map('strval', $userIds))))->get(), 'exams.datesheet', $title, null, '/exams?assessment='.$exam->getKey());
    }

    /**
     * @param  array<string, array{paper: Paper, date: string, starts: string, ends: string, room: string|null}>  $candidates
     */
    private function assertNoClash(array $candidates): void
    {
        $dates = array_values(array_unique(array_column($candidates, 'date')));
        $others = ExamSlot::query()->whereIn('date', $dates)->whereNotIn('paper_id', array_keys($candidates))->get()
            ->map(fn (ExamSlot $s) => ['paper_id' => $s->paper_id, 'section_id' => $s->section_id, 'section' => $s->section_label, 'subject' => $s->subject_name, 'date' => $s->date, 'starts' => $s->starts, 'ends' => $s->ends, 'room' => $s->room])->all();
        $mine = array_map(fn (array $c, string $id) => ['paper_id' => $id, 'section_id' => $c['paper']->section_id, 'section' => $c['paper']->section_label, 'subject' => $c['paper']->subject_name, 'date' => $c['date'], 'starts' => $c['starts'], 'ends' => $c['ends'], 'room' => $c['room']], $candidates, array_keys($candidates));
        $all = [...$mine, ...$others];

        foreach ($mine as $i => $a) {
            foreach ($all as $j => $b) {
                if ($a['paper_id'] === $b['paper_id'] || $a['date'] !== $b['date'] || ! TimetableSettings::overlaps($a['starts'], $a['ends'], $b['starts'], $b['ends'])) {
                    continue;
                }
                if ($a['section_id'] === $b['section_id']) {
                    throw new ApiException('date_sheet_clash', "{$a['section']} would sit {$a['subject']} and {$b['subject']} at the same time on {$a['date']}.", 422, ['kind' => 'section', 'section' => $a['section'], 'subjects' => [$a['subject'], $b['subject']], 'date' => $a['date']]);
                }
                if ($a['room'] !== null && $b['room'] !== null && mb_strtolower($a['room']) === mb_strtolower($b['room'])) {
                    throw new ApiException('date_sheet_clash', "Room {$a['room']} is already used by {$b['section']} ({$b['subject']}) at that time on {$a['date']}.", 422, ['kind' => 'room', 'room' => $a['room'], 'sections' => [$a['section'], $b['section']], 'date' => $a['date']]);
                }
            }
        }
    }
}
