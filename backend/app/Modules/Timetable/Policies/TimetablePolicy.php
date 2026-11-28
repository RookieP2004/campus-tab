<?php

namespace App\Modules\Timetable\Policies;

use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\Timetable\Domain\SectionSubject;
use App\Modules\Timetable\Models\Timetable;
use Illuminate\Auth\Access\Response;

/**
 * Timetables. Drafts are built by timetable.manage and published by
 * timetable.publish, each at school scope or for the sections of a Vice
 * Principal's wing. A section's week is seen by school or wing scope, its
 * class teacher, anyone who teaches in it, its students (own) and their
 * parents (child). A section outside your reach answers 404.
 */
class TimetablePolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function manage(User $actor, Timetable|SectionSubject $subject): Response
    {
        return $this->access->allows($actor, 'timetable.manage', $this->subject($subject)) ? Response::allow() : $this->deny();
    }

    public function publish(User $actor, Timetable $timetable): Response
    {
        return $this->access->allows($actor, 'timetable.publish', $this->subject($timetable)) ? Response::allow() : $this->deny();
    }

    public function viewDraft(User $actor, Timetable $timetable): Response
    {
        foreach (['timetable.manage', 'timetable.publish'] as $ability) {
            if ($this->access->allows($actor, $ability, $this->subject($timetable))) {
                return Response::allow();
            }
        }

        return Response::denyAsNotFound('The record was not found.');
    }

    public function viewSection(User $actor, SectionSubject $section): Response
    {
        foreach (['timetable.view', 'timetable.manage', 'timetable.publish'] as $ability) {
            if ($this->access->allows($actor, $ability, $section)) {
                return Response::allow();
            }
        }

        return Response::denyAsNotFound('The record was not found.');
    }

    private function subject(Timetable|SectionSubject $subject): SectionSubject
    {
        return $subject instanceof SectionSubject ? $subject : new SectionSubject($subject->section_id, $subject->wing);
    }

    private function deny(): Response
    {
        return Response::deny('You do not have permission to do this.', 'permission_denied');
    }
}
