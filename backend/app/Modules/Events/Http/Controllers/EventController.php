<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Events\Domain\Events;
use App\Modules\Events\Domain\Ics;
use App\Modules\Events\Domain\SchoolCalendar;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The school calendar.
 *
 *   GET    /events ?from&to               holidays, exam dates and the events meant for you; `can`
 *   GET    /events/calendar.ics ?from&to  the same as an iCalendar file
 *   GET    /events/options                wings, classes, sections and roles to aim an event at (office)
 *   GET    /events/{id}                   one event (approval panel), with what you may do
 *   GET    /events/{id}/ics               one event as an iCalendar file
 *   POST   /events { title, date, end_date?, starts?, ends?, place?, description?, audience{type, values[]}, closes_school? }
 *   PATCH  /events/{id}                   same fields
 *   DELETE /events/{id}                   to the recycle bin (and the holiday it wrote)
 *   POST   /events/{id}/approve · /reject { note }   an event that closes the school
 */
class EventController
{
    public function __construct(
        private readonly Events $events,
        private readonly SchoolCalendar $calendar,
        private readonly AccessControl $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $user = $this->user($request);

        return response()->json([
            'data' => $this->calendar->items($user, $from, $to),
            'from' => $from, 'to' => $to,
            'can' => ['manage' => $this->access->allows($user, 'events.manage'), 'approve' => $this->access->allows($user, 'events.approve')],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $event = SchoolEvent::query()->findOrFail($id);
        Gate::authorize('view', $event);
        $user = $this->user($request);

        return response()->json(['data' => SchoolCalendar::present($event) + ['can' => [
            'manage' => $this->access->allows($user, 'events.manage'),
            'approve' => $event->status === SchoolEvent::PENDING && $this->access->allows($user, 'events.approve'),
        ]]]);
    }

    public function ics(Request $request): Response
    {
        [$from, $to] = $this->range($request, 366);
        $tenant = $this->tenant($request);

        return $this->icsResponse(Ics::build($tenant->id, $tenant->name, $this->calendar->items($this->user($request), $from, $to)), 'school-calendar.ics');
    }

    public function eventIcs(Request $request, string $id): Response
    {
        $event = SchoolEvent::query()->findOrFail($id);
        Gate::authorize('view', $event);
        $tenant = $this->tenant($request);

        return $this->icsResponse(Ics::build($tenant->id, $tenant->name, [SchoolCalendar::present($event)]), 'event.ics');
    }

    public function options(): JsonResponse
    {
        Gate::authorize('manage', SchoolEvent::class);
        $year = AcademicYear::current();
        $yearId = $year instanceof AcademicYear ? (string) $year->getKey() : '';
        $sections = Section::query()->where('year_id', $yearId)->get();

        return response()->json(['data' => [
            'wings' => $sections->pluck('wing')->filter()->unique()->sort()->values(),
            'classes' => SchoolClass::query()->where('year_id', $yearId)->orderBy('order')->get()->map(fn ($c) => ['id' => (string) $c->getKey(), 'name' => $c->name])->values(),
            'sections' => $sections->sortBy('label')->map(fn ($s) => ['id' => (string) $s->getKey(), 'label' => $s->label])->values(),
            'roles' => SchoolEvent::ROLES,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage', SchoolEvent::class);
        $event = $this->events->create($this->user($request), $this->tenant($request), $this->validated($request, true));

        return response()->json(['data' => SchoolCalendar::present($event)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        Gate::authorize('manage', SchoolEvent::class);
        $event = SchoolEvent::query()->findOrFail($id);
        $event = $this->events->update($this->user($request), $this->tenant($request), $event, $this->validated($request, false));

        return response()->json(['data' => SchoolCalendar::present($event)]);
    }

    public function destroy(string $id): JsonResponse
    {
        Gate::authorize('manage', SchoolEvent::class);
        $this->events->delete(SchoolEvent::query()->findOrFail($id));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, true);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        return $this->decide($request, $id, false);
    }

    private function decide(Request $request, string $id, bool $approve): JsonResponse
    {
        Gate::authorize('approve', SchoolEvent::class);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:300']])['note'] ?? null;
        $event = $this->events->decide($this->user($request), $this->tenant($request), SchoolEvent::query()->findOrFail($id), $approve, $note);

        return response()->json(['data' => SchoolCalendar::present($event)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'date' => [$required, 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'starts' => ['nullable', 'date_format:H:i'],
            'ends' => ['nullable', 'date_format:H:i'],
            'place' => ['nullable', 'string', 'max:120'],
            'audience' => [$required, 'array'],
            'audience.type' => ['required_with:audience', Rule::in(SchoolEvent::AUDIENCES)],
            'audience.values' => ['array', 'max:100'],
            'audience.values.*' => ['string', 'max:30'],
            'closes_school' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(Request $request, int $maxDays = 190): array
    {
        $input = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $from = $input['from'] ?? CarbonImmutable::now('Asia/Kolkata')->startOfMonth()->toDateString();
        $to = $input['to'] ?? CarbonImmutable::parse($from)->addMonths(2)->endOfMonth()->toDateString();
        if ($to < $from || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > $maxDays) {
            throw new ApiException('range_invalid', 'Choose a shorter range of dates.', 422);
        }

        return [$from, $to];
    }

    private function icsResponse(string $body, string $name): Response
    {
        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
