<?php

namespace App\Modules\ExamSchedule\Http\Controllers;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Assessment\Models\Assessment;
use App\Modules\Assessment\Models\Paper;
use App\Modules\ExamSchedule\Domain\DateSheets;
use App\Modules\ExamSchedule\Domain\Invigilation;
use App\Modules\ExamSchedule\Models\ExamSlot;
use App\Modules\ExamSchedule\Models\InvigilationDuty;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\SectionSubject;
use App\Support\Http\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The exam date sheet and invigilation.
 *
 *   GET  /exams/datesheets                          exams and their classes you may see (drafts for the office)
 *   GET  /exams/{id}/datesheet ?class_id            a class's date sheet
 *   PUT  /exams/{id}/datesheet { class_id, rows[{ subject_id, date, starts, ends, rooms{section_id: room} }] }
 *   POST /exams/{id}/datesheet/publish { class_id } students and parents see it, and are told
 *   GET  /exams/{id}/duties                         duties per teacher in this exam (office)
 *   GET  /exams/slots/{slot}/suggestions            teachers free to watch that room, fewest duties first
 *   POST /exams/duties { exam_slot_id, teacher_id } give a duty
 *   POST /exams/duties/{id}/remove                  take it back (kept, inactive)
 *   GET  /exams/duties/me                           my duties
 */
class ExamScheduleController
{
    public function __construct(
        private readonly DateSheets $sheets,
        private readonly Invigilation $invigilation,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $office = $this->access->allows($user, 'datesheet.manage') || $this->access->allows($user, 'datesheet.view');
        $year = AcademicYear::current();
        $exams = Assessment::query()->where('kind', 'exam')->where('year_id', $year instanceof AcademicYear ? (string) $year->getKey() : '')->orderBy('from', 'desc')->get();
        $out = [];

        foreach ($exams as $exam) {
            $papers = Paper::query()->where('assessment_id', (string) $exam->getKey())->get(['section_id']);
            $sections = Section::query()->whereIn('_id', $papers->pluck('section_id')->unique()->values()->all())->get();
            $published = ExamSlot::query()->where('assessment_id', (string) $exam->getKey())->whereNotNull('published_at')->pluck('class_id')->map(fn ($c) => (string) $c)->unique()->all();
            $classes = [];
            foreach ($sections->groupBy('class_id') as $classId => $rows) {
                $isPublished = in_array((string) $classId, $published, true);
                $mine = $rows->contains(fn (Section $s) => Gate::allows('viewDateSheet', [ExamSlot::class, new SectionSubject((string) $s->getKey(), $s->wing, true)]));
                if (! $office && (! $isPublished || ! $mine)) {
                    continue;
                }
                $classes[] = ['class_id' => (string) $classId, 'name' => SchoolClass::query()->find($classId)?->name, 'published' => $isPublished];
            }
            if ($classes !== []) {
                usort($classes, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));
                $out[] = ['id' => (string) $exam->getKey(), 'name' => $exam->name, 'from' => $exam->from, 'to' => $exam->to, 'classes' => $classes];
            }
        }

        return response()->json(['data' => $out, 'can' => ['manage' => $this->access->allows($user, 'datesheet.manage'), 'assign' => $this->access->allows($user, 'invigilation.assign')]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $this->user($request);
        [$exam, $classId] = $this->examAndClass($request, $id);
        $sheet = $this->sheets->sheet($exam, $classId);
        $manage = $this->access->allows($user, 'datesheet.manage');

        if (! $manage) {
            $sections = Section::query()->where('class_id', $classId)->get();
            $allowed = $sections->contains(fn (Section $s) => Gate::allows('viewDateSheet', [ExamSlot::class, new SectionSubject((string) $s->getKey(), $s->wing, true)]));
            $office = $this->access->allows($user, 'datesheet.view');
            if (! $allowed || (! $sheet['published'] && ! $office)) {
                throw new ApiException('not_found', 'The record was not found.', 404);
            }
        }
        $assign = $this->access->allows($user, 'invigilation.assign');
        if (! $assign) {
            foreach ($sheet['rows'] as &$row) {
                foreach ($row['papers'] as &$paper) {
                    $paper['invigilators'] = [];
                }
            }
            unset($row, $paper);
        }

        return response()->json(['data' => [
            'exam' => ['id' => (string) $exam->getKey(), 'name' => $exam->name, 'from' => $exam->from, 'to' => $exam->to],
            'class' => ['id' => $classId, 'name' => SchoolClass::query()->find($classId)?->name],
            'rows' => $sheet['rows'], 'published' => $sheet['published'],
            'can' => ['manage' => $manage, 'assign' => $assign],
        ]]);
    }

    public function save(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage', ExamSlot::class);
        [$exam, $classId] = $this->examAndClass($request, $id);
        /** @var list<array{subject_id: string, date: string, starts: string, ends: string, rooms?: array<string, string|null>}> $rows */
        $rows = $request->validate([
            'rows' => ['required', 'array', 'max:30'],
            'rows.*.subject_id' => ['required', 'string', 'max:30'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.starts' => ['required', 'date_format:H:i'],
            'rows.*.ends' => ['required', 'date_format:H:i'],
            'rows.*.rooms' => ['sometimes', 'array'],
            'rows.*.rooms.*' => ['nullable', 'string', 'max:30'],
        ])['rows'];
        $this->sheets->save($this->tenant($request), $exam, $classId, array_values($rows));

        return $this->show($request, $id);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage', ExamSlot::class);
        [$exam, $classId] = $this->examAndClass($request, $id);
        $this->sheets->publish($this->tenant($request), $exam, $classId);

        return $this->show($request, $id);
    }

    public function duties(Request $request, string $id): JsonResponse
    {
        Gate::authorize('assign', ExamSlot::class);
        $exam = Assessment::query()->where('kind', 'exam')->findOrFail($id);
        $rows = InvigilationDuty::query()->where('assessment_id', (string) $exam->getKey())->where('active', true)->get();
        $counts = $rows->groupBy('teacher_id')->map(fn ($d) => ['teacher_id' => (string) $d->first()?->teacher_id, 'name' => $d->first()?->teacher_name, 'duties' => $d->count()])->sortBy('name')->values();

        return response()->json(['data' => ['counts' => $counts, 'max_per_day' => $this->invigilation->maxPerDay()]]);
    }

    public function suggestions(Request $request, string $slot): JsonResponse
    {
        Gate::authorize('assign', ExamSlot::class);

        return response()->json(['data' => $this->invigilation->suggestions(ExamSlot::query()->findOrFail($slot))]);
    }

    public function assign(Request $request): JsonResponse
    {
        Gate::authorize('assign', ExamSlot::class);
        $input = $request->validate(['exam_slot_id' => ['required', 'string', 'max:30'], 'teacher_id' => ['required', 'string', 'max:30']]);
        $slot = ExamSlot::query()->find($input['exam_slot_id']) ?? throw new ApiException('not_found', 'The record was not found.', 404);
        $duty = $this->invigilation->assign($this->user($request), $this->tenant($request), $slot, $input['teacher_id']);

        return response()->json(['data' => Invigilation::present($duty)], 201);
    }

    public function remove(Request $request, string $id): JsonResponse
    {
        Gate::authorize('assign', ExamSlot::class);

        return response()->json(['data' => Invigilation::present($this->invigilation->remove($this->user($request), $this->tenant($request), InvigilationDuty::query()->findOrFail($id)))]);
    }

    public function mine(Request $request): JsonResponse
    {
        $staff = Staff::query()->where('user_id', (string) $this->user($request)->getKey())->first();
        if (! $staff instanceof Staff) {
            throw new ApiException('staff_record_required', 'Duties need a staff record linked to your account.', 404);
        }
        $rows = InvigilationDuty::query()->where('teacher_id', (string) $staff->getKey())->where('active', true)->orderBy('date')->orderBy('starts')->get();

        return response()->json(['data' => $rows->map(fn (InvigilationDuty $d) => Invigilation::present($d))->values()]);
    }

    /**
     * @return array{0: Assessment, 1: string}
     */
    private function examAndClass(Request $request, string $id): array
    {
        $exam = Assessment::query()->where('kind', 'exam')->findOrFail($id);
        $classId = (string) $request->validate(['class_id' => ['required', 'string', 'max:30']])['class_id'];
        SchoolClass::query()->findOrFail($classId);

        return [$exam, $classId];
    }

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->attributes->get('tenant');

        return $tenant instanceof Tenant ? $tenant : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }
}
