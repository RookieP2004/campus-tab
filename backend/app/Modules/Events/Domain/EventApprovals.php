<?php

namespace App\Modules\Events\Domain;

use App\Modules\Approvals\Domain\ApprovalSource;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\Licensing\Domain\Modules;

/**
 * Events that close the school, waiting for the Principal, in the shared
 * approvals inbox.
 */
class EventApprovals implements ApprovalSource
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly Modules $modules,
    ) {}

    public function kind(): string
    {
        return 'events';
    }

    public function itemsFor(User $user): array
    {
        if (! $this->modules->enabled('events') || ! $this->access->allows($user, 'events.approve')) {
            return [];
        }

        return SchoolEvent::query()->where('status', SchoolEvent::PENDING)->orderBy('created_at')->limit(100)->get()->map(fn (SchoolEvent $e) => [
            'kind' => 'events',
            'id' => (string) $e->getKey(),
            'title' => $e->title,
            'detail' => null,
            'subtitle' => ['from' => $e->date, 'to' => $e->end_date, 'by' => $e->created_by['name'] ?? null],
            'status' => $e->status,
            'at' => $e->created_at?->toIso8601String(),
            'link' => '/events?date='.$e->date,
            'flags' => ['closes_school'],
        ])->values()->all();
    }
}
