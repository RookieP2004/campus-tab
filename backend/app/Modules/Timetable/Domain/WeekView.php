<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\Section;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Timetable\Models\Arrangement;
use App\Modules\Timetable\Models\Timetable;
use Carbon\CarbonImmutable;

/**
 * A week (Monday to Sunday, school days only) of a section's or a
 * teacher's timetable, read from the version in force on each day, with
 * the arrangement periods on top and holidays closed.
 */
class WeekView
{
    public function __construct(
        private readonly Timetables $timetables,
        private readonly TimetableSettings $settings,
        private readonly TeacherSchedule $schedule,
    ) {}

    /**
     * @return array{start: string, dates: list<string>}
     */
    public function week(string $date): array
    {
        $start = CarbonImmutable::parse($date)->startOfWeek(CarbonImmutable::MONDAY);
        $days = $this->settings->all()['days'];
        $dates = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $start->addDays($i);
            if (in_array($d->isoWeekday(), $days, true)) {
                $dates[] = $d->toDateString();
            }
        }

        return ['start' => $start->toDateString(), 'dates' => $dates];
    }

    /**
     * @return array<string, mixed>
     */
    public function section(Section $section, string $date): array
    {
        $week = $this->week($date);
        $sectionId = (string) $section->getKey();
        $arrangements = Arrangement::query()->where('section_id', $sectionId)->whereIn('date', $week['dates'])->where('active', true)->get()
            ->keyBy(fn (Arrangement $a) => $a->date.'|'.$a->period);
        $days = [];

        foreach ($week['dates'] as $d) {
            $timetable = $this->timetables->inForce($sectionId, $d);
            $holiday = CalendarEvent::holidayOn($d);
            $dow = CarbonImmutable::parse($d)->isoWeekday();
            $periods = [];
            foreach ($this->settings->bellsFor($section->wing) as $bell) {
                $slot = null;
                foreach ($timetable instanceof Timetable ? $timetable->slots : [] as $s) {
                    if ((int) $s['day'] === $dow && (int) $s['period'] === $bell['period']) {
                        $slot = $s;
                    }
                }
                $a = $arrangements[$d.'|'.$bell['period']] ?? null;
                $periods[] = [
                    'period' => $bell['period'], 'starts' => $bell['starts'], 'ends' => $bell['ends'],
                    'subject' => $slot['subject_name'] ?? null, 'teacher' => $slot['teacher_name'] ?? null, 'room' => $slot['room'] ?? null,
                    'substitute' => $a instanceof Arrangement ? $a->substitute_name : null,
                ];
            }
            $days[] = ['date' => $d, 'day' => $dow, 'holiday' => $holiday?->title, 'version' => $timetable?->version, 'periods' => $periods];
        }

        return ['section' => ['id' => $sectionId, 'label' => $section->label], 'week_start' => $week['start'], 'days' => $days, 'published' => array_filter($days, fn ($d) => $d['version'] !== null) !== []];
    }

    /**
     * @return array<string, mixed>
     */
    public function teacher(string $staffId, string $name, string $date): array
    {
        $week = $this->week($date);
        $days = [];
        foreach ($week['dates'] as $d) {
            $holiday = CalendarEvent::holidayOn($d);
            $days[] = [
                'date' => $d, 'day' => CarbonImmutable::parse($d)->isoWeekday(), 'holiday' => $holiday?->title,
                'on_leave' => TeacherSchedule::onLeave($staffId, $d),
                'periods' => $holiday === null ? $this->schedule->on($staffId, $d) : [],
            ];
        }

        return ['teacher' => ['id' => $staffId, 'name' => $name], 'week_start' => $week['start'], 'days' => $days];
    }
}
