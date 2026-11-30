<?php

namespace App\Modules\Identity\Domain\Scopes;

use App\Modules\Identity\Models\User;

/**
 * The subject-sections a subject teacher teaches ("<section_id>:<subject_id>",
 * from teaching assignments).
 *
 *  - A record about one subject-section (a paper, a markbook column) is
 *    covered when its subject_key is one of them.
 *  - A record about a section, which has a section but no subject, is
 *    covered when the teacher teaches any subject in that section.
 *  - A student (a record with elective_keys, decision 0021) is covered when
 *    the teacher teaches a compulsory subject in the student's section, or
 *    an elective there that the student takes. An elective's teacher never
 *    reaches the section's other students.
 */
class SubjectScope implements ScopeResolver
{
    public function covers(User $user, AccessSubject $subject): bool
    {
        $facts = $subject->accessFacts();
        $scope = $user->accessScope();
        $mine = $scope['subject_sections'];
        $key = $facts['subject_key'] ?? null;

        if (is_string($key)) {
            return in_array($key, $mine, true);
        }

        $section = $facts['section_id'] ?? null;

        if (! is_string($section)) {
            return false;
        }

        $taken = $facts['elective_keys'] ?? null;
        $electives = $scope['elective_sections'] ?? [];

        foreach ($mine as $taught) {
            if (! str_starts_with($taught, $section.':')) {
                continue;
            }
            if ($taken === null || ! in_array($taught, $electives, true) || in_array($taught, $taken, true)) {
                return true;
            }
        }

        return false;
    }
}
