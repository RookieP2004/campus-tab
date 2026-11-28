<?php

namespace App\Modules\Timetable\Http\Controllers;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\SectionSubject;
use App\Modules\Timetable\Domain\Timetables;
use App\Modules\Timetable\Domain\TimetableSettings;
use App\Modules\Timetable\Domain\WeekView;
use App\Modules\Timetable\Models\Timetable;
use App\Support\Http\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Timetables.
 *
 *   GET    /timetable/settings                     school days, bells by wing, load limits
 *   GET    /timetable/sections                     the sections you may see, with what is in force and any draft
 *   GET    /timetable/sections/{id}/week ?date     a section's week (students, parents, teachers, office)
 *   GET    /timetable/me ?date                     your own week as a teacher, arrangement periods included
 *   GET    /timetables ?section_id                 every version of a section (office)
 *   POST   /timetables { section_id, effective_from? }       a new draft, starting from what is in force
 *   GET    /timetables/{id}                        a version, with the section's assignments for the editor
 *   PUT    /timetables/{id} { slots[], effective_from? }      save a draft; If-Match "r<revision>"; clashes refused
 *   POST   /timetables/{id}/publish { effective_from? }       the Principal, or the wing's Vice Principal
 *   DELETE /timetables/{id}                        a draft, to the recycle bin
 */
class TimetableController
{
    public function __construct(
        private readonly Timetables $timetables,
        private readonly TimetableSettings $settings,
        private readonly WeekView $weeks,
        private readonly AccessControl $access,
    ) {}

    public function settings(): JsonResponse
    {
        return response()->json(['data' => $this->settings->all()]);
    }

    public function sections(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $today = $this->settings->today();
        $sections = $this->visibleSections($user);
        $ids = $sections->map(fn (Section $s) => (string) $s->getKey())->values()->all();
        $inForce = $this->timetables->inForceAll($today, $ids);
        $drafts = Timetable::query()->where('status', Timetable::DRAFT)->whereIn('section_id', $ids)->get()->keyBy('section_id');
        $upcoming = Timetable::query()->where('status', Timetable::PUBLISHED)->whereIn('section_id', $ids)->where('effective_from', '>', $today)->get()->groupBy('section_id');
        $classes = SchoolClass::query()->whereIn('_id', $sections->pluck('class_id')->unique()->values()->all())->get()->keyBy(fn ($c) => (string) $c->getKey());

        $rows = $sections->map(function (Section $s) use ($user, $inForce, $drafts, $upcoming, $classes) {
            $id = (string) $s->getKey();
            $subject = new SectionSubject($id, $s->wing);
            $draft = $drafts[$id] ?? null;
            $office = $this->access->allows($user, 'timetable.manage', $subject) || $this->access->allows($user, 'timetable.publish', $subject);

            return [
                'id' => $id, 'label' => $s->label, 'wing' => $s->wing, 'order' => $classes[$s->class_id]->order ?? 0,
                'in_force' => isset($inForce[$id]) ? ['id' => (string) $inForce[$id]->getKey(), 'version' => $inForce[$id]->version, 'effective_from' => $inForce[$id]->effective_from] : null,
                'upcoming' => $office ? collect($upcoming[$id] ?? [])->map(fn (Timetable $t) => ['id' => (string) $t->getKey(), 'version' => $t->version, 'effective_from' => $t->effective_from])->values()->all() : [],
                'draft' => $office && $draft instanceof Timetable ? ['id' => (string) $draft->getKey(), 'version' => $draft->version, 'effective_from' => $draft->effective_from] : null,
                'can' => [
                    'manage' => $this->access->allows($user, 'timetable.manage', $subject),
                    'publish' => $this->access->allows($user, 'timetable.publish', $subject),
                ],
            ];
        })->sortBy([['order', 'asc'], ['label', 'asc']])->values();

        return response()->json(['data' => $rows]);
    }

    public function sectionWeek(Request $request, string $id): JsonResponse
    {
        $section = Section::query()->findOrFail($id);
        Gate::authorize('viewSection', new SectionSubject($id, $section->wing, true));

        return response()->json(['data' => $this->weeks->section($section, $this->date($request))]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $staff = Staff::query()->where('user_id', (string) $user->getKey())->where('status', Staff::STATUS_ACTIVE)->first();
        if (! $staff instanceof Staff || ! $this->access->holds($user, 'timetable.view')) {
            throw new ApiException('staff_record_required', 'Your own timetable needs a staff record linked to your account.', 404);
        }

        return response()->json(['data' => $this->weeks->teacher((string) $staff->getKey(), $staff->name, $this->date($request))]);
    }

    public function index(Request $request): JsonResponse
    {
        $sectionId = (string) $request->validate(['section_id' => ['required', 'string', 'max:30']])['section_id'];
        $section = Section::query()->findOrFail($sectionId);
        Gate::authorize('viewDraft', new Timetable(['section_id' => $sectionId, 'wing' => $section->wing]));

        $versions = Timetable::query()->where('section_id', $sectionId)->orderBy('version', 'desc')->get();
        $inForce = $this->timetables->inForce($sectionId, $this->settings->today());

        return response()->json(['data' => $versions->map(fn (Timetable $t) => $this->summary($t, $inForce))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'section_id' => ['required', 'string', 'max:30'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $section = Section::query()->findOrFail($input['section_id']);
        Gate::authorize('manage', new SectionSubject((string) $section->getKey(), $section->wing));

        $draft = $this->timetables->createDraft($this->user($request), $section, $input['effective_from'] ?? null);

        return $this->answer($request, $draft, 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $timetable = Timetable::query()->findOrFail($id);
        Gate::authorize('viewDraft', $timetable);

        return $this->answer($request, $timetable);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $timetable = Timetable::query()->findOrFail($id);
        Gate::authorize('manage', $timetable);
        $header = trim((string) $request->header('If-Match'));
        if ($header === '') {
            throw new ApiException('precondition_required', 'Send If-Match with the revision of the draft you loaded.', 428);
        }
        if (preg_match('/^(?:W\/)?"?r?(\d+)"?$/', $header, $m) !== 1) {
            throw new ApiException('precondition_failed', 'If-Match must be the ETag of GET /timetables/{id}, for example "r3".', 412);
        }

        $input = $request->validate([
            'slots' => ['present', 'array', 'max:84'],
            'slots.*.day' => ['required', 'integer', 'min:1', 'max:7'],
            'slots.*.period' => ['required', 'integer', 'min:1', 'max:12'],
            'slots.*.subject_id' => ['required', 'string', 'max:30'],
            'slots.*.teacher_id' => ['nullable', 'string', 'max:30'],
            'slots.*.room' => ['nullable', 'string', 'max:30'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
        ]);

        /** @var list<array<string, mixed>> $slots */
        $slots = array_values($input['slots']);
        $saved = $this->timetables->saveDraft($timetable, $slots, $input['effective_from'] ?? null, (int) $m[1]);

        return $this->answer($request, $saved);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $timetable = Timetable::query()->findOrFail($id);
        Gate::authorize('publish', $timetable);
        $input = $request->validate(['effective_from' => ['nullable', 'date_format:Y-m-d']]);

        return $this->answer($request, $this->timetables->publish($this->user($request), $this->tenant($request), $timetable, $input['effective_from'] ?? null));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $timetable = Timetable::query()->findOrFail($id);
        Gate::authorize('manage', $timetable);
        if (! $timetable->isDraft()) {
            throw new ApiException('timetable_not_draft', 'A published timetable is kept as a record; it cannot be deleted.', 409);
        }
        $timetable->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Timetable $t, ?Timetable $inForce): array
    {
        return [
            'id' => (string) $t->getKey(), 'version' => $t->version, 'status' => $t->status, 'effective_from' => $t->effective_from,
            'in_force' => $inForce !== null && (string) $inForce->getKey() === (string) $t->getKey(),
            'created_by' => $t->created_by['name'] ?? null, 'published_by' => $t->published_by['name'] ?? null,
            'published_at' => $t->published_at?->toIso8601String(), 'periods' => count($t->slots),
        ];
    }

    private function answer(Request $request, Timetable $t, int $status = 200): JsonResponse
    {
        $user = $this->user($request);
        $subject = new SectionSubject($t->section_id, $t->wing);
        $assignments = TeachingAssignment::query()->where('year_id', $t->year_id)->where('section_id', $t->section_id)->get();
        $subjects = Subject::query()->whereIn('_id', $assignments->pluck('subject_id')->unique()->values()->all())->get()->keyBy(fn ($s) => (string) $s->getKey());
        $teachers = Staff::query()->whereIn('_id', $assignments->pluck('teacher_id')->unique()->values()->all())->get()->keyBy(fn ($s) => (string) $s->getKey());
        $inForce = $this->timetables->inForce($t->section_id, $this->settings->today());

        return response()->json(['data' => array_merge($this->summary($t, $inForce), [
            'section' => ['id' => $t->section_id, 'label' => $t->section_label, 'wing' => $t->wing],
            'revision' => $t->revision,
            'slots' => $t->slots,
            'bells' => $this->settings->bellsFor($t->wing),
            'days' => $this->settings->all()['days'],
            'options' => $assignments->map(fn (TeachingAssignment $a) => [
                'subject_id' => $a->subject_id, 'subject' => $subjects[$a->subject_id]->name ?? '', 'teacher_id' => $a->teacher_id, 'teacher' => $teachers[$a->teacher_id]->name ?? '',
            ])->sortBy('subject')->values(),
            'can' => [
                'edit' => $t->isDraft() && $this->access->allows($user, 'timetable.manage', $subject),
                'publish' => $t->isDraft() && $this->access->allows($user, 'timetable.publish', $subject),
            ],
        ])], $status)->header('ETag', $t->etag());
    }

    /**
     * @return Collection<int, Section>
     */
    private function visibleSections(User $user): Collection
    {
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear) {
            return collect();
        }
        $all = Section::query()->where('year_id', (string) $year->getKey())->get();
        $scope = $user->accessScope();
        $scopes = array_unique([...$this->access->scopesFor($user, 'timetable.view'), ...$this->access->scopesFor($user, 'timetable.manage'), ...$this->access->scopesFor($user, 'timetable.publish')]);

        if (in_array('school', $scopes, true)) {
            return $all;
        }

        $ids = [];
        if (in_array('class', $scopes, true)) {
            $ids = [...$ids, ...$scope['class_sections']];
        }
        if (in_array('subject', $scopes, true)) {
            $ids = [...$ids, ...array_map(fn (string $k) => explode(':', $k)[0], $scope['subject_sections'])];
        }
        $children = [];
        if (in_array('child', $scopes, true)) {
            $children = $scope['children'];
        }
        if (in_array('own', $scopes, true)) {
            $me = Student::query()->where('user_id', (string) $user->getKey())->first();
            if ($me instanceof Student) {
                $children[] = (string) $me->getKey();
            }
        }
        if ($children !== []) {
            $ids = [...$ids, ...Enrolment::query()->where('year_id', (string) $year->getKey())->whereIn('student_id', $children)->pluck('section_id')->map(fn ($id) => (string) $id)->all()];
        }
        $wings = in_array('wing', $scopes, true) ? $scope['wings'] : [];

        return $all->filter(fn (Section $s) => in_array((string) $s->getKey(), $ids, true) || ($s->wing !== null && in_array($s->wing, $wings, true)))->values();
    }

    private function date(Request $request): string
    {
        $date = (string) $request->query('date', $this->settings->today());

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : $this->settings->today();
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
