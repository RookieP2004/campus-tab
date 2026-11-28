<?php

namespace App\Modules\Ptm\Policies;

use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Parent-teacher meetings. Creating and deleting a meeting is the office's
 * (ptm.manage); the summary is the Principal's, or a Vice Principal's for
 * their wing (ptm.summary). Teachers' slots and parents' bookings are
 * checked record by record in Ptm (own slots, own children).
 */
class PtmPolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function manage(User $actor): Response
    {
        return $this->access->allows($actor, 'ptm.manage') ? Response::allow() : $this->deny();
    }

    public function summary(User $actor): Response
    {
        return $this->access->holds($actor, 'ptm.summary') ? Response::allow() : $this->deny();
    }

    private function deny(): Response
    {
        return Response::deny('You do not have permission to do this.', 'permission_denied');
    }
}
