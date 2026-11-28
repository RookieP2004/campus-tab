<?php

namespace App\Modules\Events\Policies;

use App\Modules\Events\Domain\EventAudience;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * School events. The Clerk, the Principal and the Chief add and change
 * them (events.manage); the Principal and the Chief approve events that
 * close the school (events.approve). Anyone else sees only the published
 * events meant for them; any other event answers 404.
 */
class EventPolicy
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly EventAudience $audience,
    ) {}

    public function view(User $actor, SchoolEvent $event): Response
    {
        $office = $this->access->allows($actor, 'events.manage') || $this->access->allows($actor, 'events.approve');
        if ($office || ($event->status === SchoolEvent::PUBLISHED && $this->audience->reaches($actor, $event))) {
            return Response::allow();
        }

        return Response::denyAsNotFound('The record was not found.');
    }

    public function manage(User $actor): Response
    {
        return $this->access->allows($actor, 'events.manage') ? Response::allow() : $this->deny();
    }

    public function approve(User $actor): Response
    {
        return $this->access->allows($actor, 'events.approve') ? Response::allow() : $this->deny();
    }

    private function deny(): Response
    {
        return Response::deny('You do not have permission to do this.', 'permission_denied');
    }
}
