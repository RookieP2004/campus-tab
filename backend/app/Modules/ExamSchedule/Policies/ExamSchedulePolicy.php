<?php

namespace App\Modules\ExamSchedule\Policies;

use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\Timetable\Domain\SectionSubject;
use Illuminate\Auth\Access\Response;

/**
 * The date sheet and invigilation. The Clerk, the Principal and the Chief
 * build and publish date sheets (datesheet.manage) and give duties
 * (invigilation.assign). A published date sheet is seen by the people of
 * its sections (datesheet.view: wing, class, subject, own student, child);
 * anything else answers 404.
 */
class ExamSchedulePolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function manage(User $actor): Response
    {
        return $this->access->allows($actor, 'datesheet.manage') ? Response::allow() : $this->deny();
    }

    public function assign(User $actor): Response
    {
        return $this->access->allows($actor, 'invigilation.assign') ? Response::allow() : $this->deny();
    }

    public function viewDateSheet(User $actor, SectionSubject $section): Response
    {
        return $this->access->allows($actor, 'datesheet.view', $section) || $this->access->allows($actor, 'datesheet.manage')
            ? Response::allow()
            : Response::denyAsNotFound('The record was not found.');
    }

    private function deny(): Response
    {
        return Response::deny('You do not have permission to do this.', 'permission_denied');
    }
}
