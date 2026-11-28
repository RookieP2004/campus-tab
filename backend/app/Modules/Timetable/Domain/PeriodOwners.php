<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Identity\Models\User;
use App\Modules\Licensing\Domain\Modules;
use App\Modules\People\Models\Staff;
use App\Modules\Timetable\Models\Arrangement;

/**
 * Who teaches a section's period on a date, for period-mode attendance:
 * the teacher the published timetable names, or the substitute arranged
 * in their place. Answers null when the timetable module is off or the
 * section has no timetable in force, so attendance keeps its Phase 4 rule.
 */
class PeriodOwners
{
    public function __construct(
        private readonly Modules $modules,
        private readonly Timetables $timetables,
        private readonly TeacherSchedule $schedule,
    ) {}

    /**
     * @return list<string>|null staff ids; an empty list means nobody is timetabled
     */
    public function staffIds(Section $section, string $date, int $period): ?array
    {
        if (! $this->modules->enabled('timetable') || $this->timetables->inForce((string) $section->getKey(), $date) === null) {
            return null;
        }

        $arranged = $this->arrangement($section, $date, $period);
        if ($arranged instanceof Arrangement) {
            return [$arranged->substitute_id];
        }

        $lesson = $this->schedule->lessonAt((string) $section->getKey(), $date, $period);
        $teacher = $lesson['slot']['teacher_id'] ?? null;

        return is_string($teacher) ? [$teacher] : [];
    }

    /**
     * @return array{subject: string|null, teacher: string|null, substitute: string|null, starts: string|null, ends: string|null}|null
     */
    public function lesson(Section $section, string $date, int $period): ?array
    {
        if (! $this->modules->enabled('timetable')) {
            return null;
        }
        $lesson = $this->schedule->lessonAt((string) $section->getKey(), $date, $period);
        if ($lesson === null) {
            return null;
        }
        $arranged = $this->arrangement($section, $date, $period);

        return [
            'subject' => $lesson['slot']['subject_name'] ?? null, 'teacher' => $lesson['slot']['teacher_name'] ?? null,
            'substitute' => $arranged?->substitute_name, 'starts' => $lesson['starts'], 'ends' => $lesson['ends'],
        ];
    }

    public static function staffIdOf(User $user): string
    {
        $staff = Staff::query()->where('user_id', (string) $user->getKey())->first();

        return $staff instanceof Staff ? (string) $staff->getKey() : '-';
    }

    private function arrangement(Section $section, string $date, int $period): ?Arrangement
    {
        return Arrangement::query()->where('section_id', (string) $section->getKey())->where('date', $date)->where('period', $period)->where('active', true)->first();
    }
}
