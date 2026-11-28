<?php

namespace App\Modules\Events\Domain;

use App\Modules\Assessment\Models\Assessment;
use App\Modules\Assessment\Models\Paper;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\Licensing\Domain\Modules;

/**
 * One school calendar: the approved holidays (Phase 4), the exam dates
 * (Phase 6, to the people whose sections sit the exam) and the school
 * events meant for this person. Events still waiting for approval, or
 * turned down, are shown only to those who keep or approve the calendar.
 */
class SchoolCalendar
{
    public function __construct(
        private readonly EventAudience $audience,
        private readonly AccessControl $access,
        private readonly Modules $modules,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function items(User $user, string $from, string $to): array
    {
        $items = [];
        $office = $this->access->allows($user, 'events.manage') || $this->access->allows($user, 'events.approve');

        $linked = SchoolEvent::query()->whereNotNull('holiday_id')->pluck('holiday_id')->map(fn ($id) => (string) $id)->all();
        foreach (CalendarEvent::query()->where('status', 'approved')->where('date', '<=', $to)->where('end_date', '>=', $from)->get() as $h) {
            if (in_array((string) $h->getKey(), $linked, true)) {
                continue; // shown as the event that closed the school
            }
            $items[] = [
                'kind' => $h->type === 'holiday' ? 'holiday' : 'event', 'id' => 'holiday:'.$h->getKey(), 'title' => $h->title,
                'date' => $h->date, 'end_date' => $h->end_date, 'starts' => null, 'ends' => null, 'place' => null, 'description' => null,
                'audience' => ['type' => 'school', 'values' => []], 'closes_school' => $h->type === 'holiday', 'status' => 'published',
            ];
        }

        if ($this->modules->enabled('assessment')) {
            $facts = $this->audience->facts($user);
            $seesAll = $this->audience->seesAll($user);
            $exams = Assessment::query()->where('kind', 'exam')->where('from', '<=', $to)->where('to', '>=', $from)->get();
            $sections = Paper::query()->whereIn('assessment_id', $exams->map(fn ($a) => (string) $a->getKey())->all())->get(['assessment_id', 'section_id'])
                ->groupBy('assessment_id')->map(fn ($papers) => $papers->pluck('section_id')->unique()->values()->all());
            foreach ($exams as $exam) {
                $for = $sections[(string) $exam->getKey()] ?? [];
                if (! $seesAll && array_intersect($for, $facts['sections']) === []) {
                    continue;
                }
                $items[] = [
                    'kind' => 'exam', 'id' => 'exam:'.$exam->getKey(), 'title' => $exam->name, 'date' => $exam->from, 'end_date' => $exam->to,
                    'starts' => null, 'ends' => null, 'place' => null, 'description' => null, 'audience' => ['type' => 'section', 'values' => $for],
                    'closes_school' => false, 'status' => 'published',
                ];
            }
        }

        $events = SchoolEvent::query()->where('date', '<=', $to)->where('end_date', '>=', $from)->get();
        foreach ($events as $e) {
            if ($e->status !== SchoolEvent::PUBLISHED && ! $office) {
                continue;
            }
            if (! $this->audience->reaches($user, $e)) {
                continue;
            }
            $items[] = self::present($e);
        }

        usort($items, fn ($a, $b) => [$a['date'], (string) $a['starts'], $a['title']] <=> [$b['date'], (string) $b['starts'], $b['title']]);

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(SchoolEvent $e): array
    {
        return [
            'kind' => 'event', 'id' => (string) $e->getKey(), 'title' => $e->title, 'date' => $e->date, 'end_date' => $e->end_date,
            'starts' => $e->starts, 'ends' => $e->ends, 'place' => $e->place, 'description' => $e->description, 'audience' => $e->audience,
            'closes_school' => $e->closes_school, 'status' => $e->status, 'created_by' => $e->created_by['name'] ?? null,
            'decided_by' => $e->decided_by['name'] ?? null, 'decision_note' => $e->decision_note,
        ];
    }
}
