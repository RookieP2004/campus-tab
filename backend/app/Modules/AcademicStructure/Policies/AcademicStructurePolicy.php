<?php

namespace App\Modules\AcademicStructure\Policies;

use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Years, classes, sections, subjects and teaching assignments. Staff can
 * view them (academic.view); the Chief and Principal set them up
 * (academic.manage); Staff Affairs changes teachers' classes and subjects
 * (academic.allocate).
 */
class AcademicStructurePolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function viewAny(User $actor): Response
    {
        return $this->can($actor, 'academic.view');
    }

    public function manage(User $actor): Response
    {
        return $this->can($actor, 'academic.manage');
    }

    /**
     * Teachers' classes and subjects only (Class Mentor sections, teaching
     * assignments): academic.manage or academic.allocate (the Staff Affairs
     * duty). Domain\AllocationRights adds the no-self rule.
     */
    public function allocate(User $actor): Response
    {
        return $this->access->allows($actor, 'academic.manage') || $this->access->allows($actor, 'academic.allocate')
            ? Response::allow()
            : Response::deny('You do not have permission to do this.', 'permission_denied');
    }

    private function can(User $actor, string $ability): Response
    {
        return $this->access->allows($actor, $ability)
            ? Response::allow()
            : Response::deny('You do not have permission to do this.', 'permission_denied');
    }
}
