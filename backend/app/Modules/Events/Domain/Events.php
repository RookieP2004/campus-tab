<?php

namespace App\Modules\Events\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\SchoolRole;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Adding, changing and deciding school events.
 *
 *  - The Clerk (events.manage) adds and changes events. An event that does
 *    not close the school is published at once and its audience is told.
 *  - An event that closes the school waits for the Principal
 *    (events.approve). Approving writes an approved holiday into the
 *    holiday calendar for its dates (so registers close), then tells the
 *    audience. Rejecting needs a note.
 *  - Changing a closing event, or making an event close the school, sends
 *    it back to the Principal. Deleting an event (to the recycle bin) also
 *    removes the holiday it wrote.
 * Notifications are generic: no title, date or audience.
 */
class Events
{
    public function __construct(
        private readonly EventAudience $audience,
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(User $actor, Tenant $tenant, array $input): SchoolEvent
    {
        $clean = $this->clean($input);
        $event = SchoolEvent::create($clean + [
            'status' => $clean['closes_school'] ? SchoolEvent::PENDING : SchoolEvent::PUBLISHED,
            'created_by' => self::who($actor),
        ]);

        $this->announce($tenant, $event);

        return $event;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(User $actor, Tenant $tenant, SchoolEvent $event, array $input): SchoolEvent
    {
        $clean = $this->clean(array_merge([
            'title' => $event->title, 'description' => $event->description, 'date' => $event->date, 'end_date' => $event->end_date,
            'starts' => $event->starts, 'ends' => $event->ends, 'place' => $event->place, 'audience' => $event->audience, 'closes_school' => $event->closes_school,
        ], $input));

        $wasPublished = $event->status === SchoolEvent::PUBLISHED;
        DB::connection('mongodb')->transaction(function () use ($event, $clean): void {
            // A closing event goes (back) to the Principal; its holiday waits with it.
            if ($clean['closes_school']) {
                $this->removeHoliday($event);
                $clean['status'] = SchoolEvent::PENDING;
                $clean['decided_by'] = null;
                $clean['decision_note'] = null;
            } else {
                $this->removeHoliday($event);
                $clean['status'] = SchoolEvent::PUBLISHED;
            }
            $event->fill($clean)->save();
        }, 5);

        if (! $wasPublished || $event->status === SchoolEvent::PENDING) {
            $this->announce($tenant, $event);
        }

        return $event;
    }

    public function decide(User $actor, Tenant $tenant, SchoolEvent $event, bool $approve, ?string $note): SchoolEvent
    {
        if ($event->status !== SchoolEvent::PENDING) {
            throw new ApiException('event_not_pending', 'Only an event waiting for approval can be decided.', 409);
        }
        if (! $approve && mb_strlen(trim((string) $note)) < 3) {
            throw new ApiException('note_required', 'Say why the event is not approved.', 422);
        }

        // Decided on a fresh copy inside the transaction: if two people decide at
        // once, both write this event, so one transaction conflicts, runs again,
        // finds it no longer pending and stops (no second holiday).
        $event = DB::connection('mongodb')->transaction(function () use ($actor, $event, $approve, $note): SchoolEvent {
            $event = SchoolEvent::query()->findOrFail((string) $event->getKey());
            if ($event->status !== SchoolEvent::PENDING) {
                throw new ApiException('event_not_pending', 'Only an event waiting for approval can be decided.', 409);
            }
            $holidayId = null;
            if ($approve) {
                $holiday = CalendarEvent::create([
                    'date' => $event->date, 'end_date' => $event->end_date, 'type' => 'holiday', 'title' => $event->title, 'status' => 'approved',
                    'created_by' => $event->created_by, 'decided_by' => self::who($actor), 'decision_note' => 'From the school calendar event',
                ]);
                $holidayId = (string) $holiday->getKey();
            }
            $event->fill([
                'status' => $approve ? SchoolEvent::PUBLISHED : SchoolEvent::REJECTED, 'holiday_id' => $holidayId,
                'decided_by' => self::who($actor), 'decision_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ])->save();

            return $event;
        }, 5);

        $this->announce($tenant, $event);

        return $event;
    }

    public function delete(SchoolEvent $event): void
    {
        DB::connection('mongodb')->transaction(function () use ($event): void {
            $this->removeHoliday($event);
            $event->delete();
        }, 5);
    }

    private function removeHoliday(SchoolEvent $event): void
    {
        if ($event->holiday_id !== null) {
            CalendarEvent::query()->where('_id', $event->holiday_id)->first()?->delete();
            $event->holiday_id = null;
        }
    }

    /** Published: tell the audience. Waiting: tell whoever may approve it. */
    private function announce(Tenant $tenant, SchoolEvent $event): void
    {
        if ($event->status === SchoolEvent::PUBLISHED) {
            $this->notifier->notify($tenant, $this->audience->users($event), 'events.new', 'There is a new event on the school calendar', null, '/events?date='.$event->date);
        } elseif ($event->status === SchoolEvent::PENDING) {
            // Whoever holds events.approve at school scope, in any role (custom ones too).
            $roles = SchoolRole::query()->get()->filter(fn (SchoolRole $r) => in_array('events.approve:school', (array) $r->permissions, true))->pluck('name')->values()->all();
            $approvers = array_filter(User::query()->where('status', User::STATUS_ACTIVE)->whereIn('roles', $roles)->get()->all(), fn (User $u) => $this->access->allows($u, 'events.approve'));
            $this->notifier->notify($tenant, $approvers, 'events.waiting', 'A calendar event is waiting for your approval', null, '/events?date='.$event->date);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{title: string, description: string|null, date: string, end_date: string, starts: string|null, ends: string|null, place: string|null, audience: array{type: string, values: list<string>}, closes_school: bool}
     */
    private function clean(array $input): array
    {
        $date = (string) $input['date'];
        $end = (string) ($input['end_date'] ?? $date);
        if ($end < $date) {
            throw new ApiException('event_dates_invalid', 'The event cannot end before it starts.', 422);
        }
        $starts = isset($input['starts']) && $input['starts'] !== '' ? (string) $input['starts'] : null;
        $ends = isset($input['ends']) && $input['ends'] !== '' ? (string) $input['ends'] : null;
        if ($starts !== null && $ends !== null && $ends <= $starts) {
            throw new ApiException('event_times_invalid', 'The event must end after it starts.', 422);
        }

        $type = (string) ($input['audience']['type'] ?? 'school');
        $values = array_values(array_unique(array_map('strval', (array) ($input['audience']['values'] ?? []))));
        if (! in_array($type, SchoolEvent::AUDIENCES, true)) {
            throw new ApiException('audience_invalid', 'Choose who the event is for.', 422);
        }
        if ($type !== 'school' && $values === []) {
            throw new ApiException('audience_invalid', 'Choose at least one group the event is for.', 422);
        }
        $year = AcademicYear::current();
        $yearId = $year instanceof AcademicYear ? (string) $year->getKey() : '';
        $known = match ($type) {
            'school' => [],
            'role' => SchoolEvent::ROLES,
            'wing' => Section::query()->where('year_id', $yearId)->pluck('wing')->filter()->map(fn ($w) => (string) $w)->unique()->values()->all(),
            'class' => SchoolClass::query()->where('year_id', $yearId)->get()->map(fn ($c) => (string) $c->getKey())->all(),
            default => Section::query()->where('year_id', $yearId)->get()->map(fn ($s) => (string) $s->getKey())->all(),
        };
        if (array_diff($values, $known) !== []) {
            throw new ApiException('audience_invalid', 'One of the groups was not found.', 422);
        }
        $closes = (bool) ($input['closes_school'] ?? false);
        if ($closes && $type !== 'school') {
            throw new ApiException('closing_needs_whole_school', 'Only an event for the whole school can close the school.', 422);
        }

        return [
            'title' => trim((string) $input['title']), 'description' => isset($input['description']) && trim((string) $input['description']) !== '' ? trim((string) $input['description']) : null,
            'date' => $date, 'end_date' => $end, 'starts' => $starts, 'ends' => $ends,
            'place' => isset($input['place']) && trim((string) $input['place']) !== '' ? trim((string) $input['place']) : null,
            'audience' => ['type' => $type, 'values' => $type === 'school' ? [] : $values], 'closes_school' => $closes,
        ];
    }

    /**
     * @return array{id: string, name: string}
     */
    public static function who(User $user): array
    {
        return ['id' => (string) $user->getKey(), 'name' => $user->name];
    }
}
