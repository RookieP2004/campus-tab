<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Identity\Models\User;
use App\Modules\Licensing\Domain\Modules;
use App\Modules\People\Models\Staff;
use App\Modules\Timetable\Models\Arrangement;
use Carbon\CarbonImmutable;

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
        private readonly TimetableSettings $settings,
    ) {}

    /**
     * The periods with a lesson (a slot, with or without a teacher) on a
     * date, for each of these sections that has a timetable in force. A
     * section missing from the answer has none (or the module is off), so
     * every period is expected to be marked.
     *
     * @param  list<string>  $sectionIds
     * @return array<string, list<int>> section id => periods
     */
    public function lessonPeriods(array $sectionIds, string $date): array
    {
        if ($sectionIds === [] || ! $this->modules->enabled('timetable')) {
            return [];
        }

        $day = CarbonImmutable::parse($date)->isoWeekday();
        $out = [];
        foreach ($this->timetables->inForceAll($date, $sectionIds) as $sectionId => $timetable) {
            $periods = [];
            foreach ($timetable->slots as $slot) {
                if ((int) $slot['day'] === $day && $this->settings->bell($timetable->wing, (int) $slot['period']) !== null) {
                    $periods[] = (int) $slot['period'];
                }
            }
            $periods = array_values(array_unique($periods));
            sort($periods);
            $out[(string) $sectionId] = $periods;
        }

        return $out;
    }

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
     * A period with a timetable in force but nobody to take it: no teacher
     * in the slot, or the timetabled teacher on approved leave that period
     * (a half day's leave covers only its half, TeacherSchedule::onLeaveInPeriod)
     * with no substitute arranged. The section's Class Mentor marks these.
     */
    public function uncovered(Section $section, string $date, int $period): bool
    {
        $owners = $this->staffIds($section, $date, $period);
        if ($owners === null) {
            return false;
        }
        if ($owners === []) {
            return true;
        }
        if ($this->arrangement($section, $date, $period) instanceof Arrangement) {
            return false;
        }

        return TeacherSchedule::onLeaveInPeriod($owners[0], $date, $period);
    }

    /**
     * @return array{subject: string|null, subject_id: string|null, teacher: string|null, substitute: string|null, starts: string|null, ends: string|null}|null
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
            'subject' => $lesson['slot']['subject_name'] ?? null, 'subject_id' => isset($lesson['slot']['subject_id']) ? (string) $lesson['slot']['subject_id'] : null, 'teacher' => $lesson['slot']['teacher_name'] ?? null,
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
