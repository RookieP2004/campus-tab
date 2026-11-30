<?php

namespace App\Modules\Attendance\Domain;

use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Tenancy\Domain\DefaultConfig;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use Carbon\CarbonImmutable;

/**
 * The school's attendance settings (school config policies.attendance),
 * with defaults for keys a school has not set, and the school's own clock
 * (locale.timezone, Asia/Kolkata by default).
 *
 *   student_mode      daily (one register a day, period 0) or period (one per period)
 *   half_day_periods  periods held on a half day in the calendar, unless the entry says otherwise
 */
class AttendanceSettings
{
    public function __construct(private readonly SchoolConfigService $configs) {}

    /**
     * @return array{student_mode: string, edit_window_hours: int, min_percent_alert: int, late_entry_days: int, school_starts_at: string, periods_per_day: int, half_day_periods: int, staff: array{late_after: string, geofence: array{enabled: bool, lat?: float, lng?: float, radius_m?: int}}}
     */
    public function all(): array
    {
        $body = $this->configs->current()->body;
        $a = (array) ($body['policies']['attendance'] ?? []);
        $periods = (int) ($a['periods_per_day'] ?? 8);

        return [
            'student_mode' => (string) ($a['student_mode'] ?? 'daily'),
            'edit_window_hours' => (int) ($a['edit_window_hours'] ?? 4),
            'min_percent_alert' => (int) ($a['min_percent_alert'] ?? 75),
            'late_entry_days' => (int) ($a['late_entry_days'] ?? 7),
            'school_starts_at' => (string) ($a['school_starts_at'] ?? '08:00'),
            'periods_per_day' => $periods,
            'half_day_periods' => min((int) ($a['half_day_periods'] ?? 4), $periods),
            'staff' => [
                'late_after' => (string) ($a['staff']['late_after'] ?? '08:15'),
                'geofence' => (array) ($a['staff']['geofence'] ?? ['enabled' => false]),
            ],
        ];
    }

    public function periodMode(): bool
    {
        return $this->all()['student_mode'] === 'period';
    }

    public function timezone(): string
    {
        return (string) ($this->configs->current()->body['locale']['timezone'] ?? 'Asia/Kolkata');
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    public function today(): string
    {
        return $this->now()->toDateString();
    }

    /**
     * How many periods are held on a date: none on a holiday, the half
     * day's number on an approved half day, otherwise periods_per_day.
     */
    public function periodsOn(string $date): int
    {
        return $this->periodsOnDates([$date])[$date];
    }

    /**
     * periodsOn for many dates at once: the settings and the calendar are
     * read once (two queries for the calendar, whatever the number of dates).
     *
     * @param  list<string>  $dates
     * @return array<string, int> date => periods held
     */
    public function periodsOnDates(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $settings = $this->all();
        [$from, $to] = [min($dates), max($dates)];
        $events = fn (string $type) => CalendarEvent::query()->where('type', $type)->where('status', 'approved')->where('date', '<=', $to)->where('end_date', '>=', $from)->get();
        $holidays = $events('holiday');
        $halfDays = $events('half_day');
        $covering = fn ($events, string $date) => $events->first(fn (CalendarEvent $e) => $e->date <= $date && $e->end_date >= $date);

        $out = [];
        foreach ($dates as $date) {
            $half = $covering($halfDays, $date);
            $out[$date] = match (true) {
                $covering($holidays, $date) !== null => 0,
                $half === null => $settings['periods_per_day'],
                default => min($half->periods ?? $settings['half_day_periods'], $settings['periods_per_day']),
            };
        }

        return $out;
    }

    /**
     * When teachers stop being able to change a register on their own:
     * school start + edit_window_hours for a daily register; the period's
     * own start (from the wing's bells) + edit_window_hours in period mode.
     */
    public function windowClosesAt(string $date, int $period = 0, ?string $wing = null): CarbonImmutable
    {
        $settings = $this->all();
        $starts = $settings['school_starts_at'];

        if ($period > 0) {
            $starts = $this->bellStart($wing, $period) ?? $starts;
        }

        return CarbonImmutable::parse($date.' '.$starts, $this->timezone())->addHours($settings['edit_window_hours']);
    }

    private function bellStart(?string $wing, int $period): ?string
    {
        $bells = (array) ($this->configs->current()->body['policies']['timetable']['bells'] ?? []);
        $list = (array) ($bells[(string) $wing] ?? $bells['default'] ?? DefaultConfig::bells());

        foreach ($list as $bell) {
            if ((int) ($bell['period'] ?? 0) === $period) {
                return (string) $bell['starts'];
            }
        }

        return null;
    }
}
