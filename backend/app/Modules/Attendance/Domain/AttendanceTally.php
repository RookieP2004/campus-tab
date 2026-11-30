<?php

namespace App\Modules\Attendance\Domain;

use App\Modules\Attendance\Models\AttendanceDay;

/**
 * Period-mode figures (decision 0020), shared by the reports, the
 * dashboard and the report card.
 *
 *   a student's day   periods attended / periods held that day
 *   held              a marked period, unless the student was on approved
 *                     leave (LV) or it was a holiday (H)
 *   attended          P or L (late counts as present)
 *   the year          all periods attended / all periods held
 *
 * A date with no period registers but a daily one (marked before the
 * school switched to period mode) counts as that day's periods held, with
 * P and L all attended, HD half, A none. The calendar is read as it is now:
 * a holiday approved after marking makes the day H (nothing held), and on a
 * half day approved after marking the later periods are not held. Daily
 * mode never uses this class.
 */
class AttendanceTally
{
    public function __construct(private readonly AttendanceSettings $settings) {}

    /**
     * Each student's days in the section.
     *
     * @return array<string, array<string, array{attended: float, held: float, leave: bool, holiday: bool, periods: array<int, string>}>> student id => date => day
     */
    public function days(string $sectionId, ?string $from = null, ?string $to = null): array
    {
        $query = AttendanceDay::query()->where('section_id', $sectionId);
        if ($from !== null) {
            $query->where('date', '>=', $from);
        }
        if ($to !== null) {
            $query->where('date', '<=', $to);
        }

        $byDate = $query->get()->groupBy('date');
        $out = [];
        // The calendar as it is now: a holiday or half day approved after the registers were marked still counts.
        $heldOn = $this->settings->periodsOnDates(array_map('strval', $byDate->keys()->all()));

        foreach ($byDate as $date => $registers) {
            $date = (string) $date;
            $held = $heldOn[$date];
            $periods = $registers->filter(fn (AttendanceDay $d) => $d->period > 0);
            $daily = $registers->first(fn (AttendanceDay $d) => $d->period === 0);

            if ($held === 0) {
                // A holiday (perhaps approved later): H for everyone on a register that day.
                foreach ($registers as $register) {
                    foreach (array_keys($register->statusByStudent()) as $studentId) {
                        $day = $out[$studentId][$date] ?? self::blank();
                        $day['holiday'] = true;
                        $out[$studentId][$date] = $day;
                    }
                }

                continue;
            }

            if ($periods->isNotEmpty()) {
                foreach ($periods->sortBy('period') as $register) {
                    // Periods past a half day's last held period were not held.
                    if ($register->period > $held) {
                        continue;
                    }
                    foreach ($register->statusByStudent() as $studentId => $status) {
                        $day = $out[$studentId][$date] ?? self::blank();
                        $day['periods'][$register->period] = $status;
                        self::count($day, $status, 1.0);
                        $out[$studentId][$date] = $day;
                    }
                }

                continue;
            }

            if ($daily instanceof AttendanceDay) {
                foreach ($daily->statusByStudent() as $studentId => $status) {
                    $day = self::blank();
                    self::count($day, $status, (float) $held);
                    $out[$studentId][$date] = $day;
                }
            }
        }

        return $out;
    }

    /**
     * The cell for one day: P (every period held attended), A (none), LV
     * (on leave all day), H, or the day's % when part of it was attended.
     *
     * @param  array{attended: float, held: float, leave: bool, holiday: bool, periods: array<int, string>}|null  $day
     */
    public static function cell(?array $day): string|float|null
    {
        if ($day === null) {
            return null;
        }
        if ($day['held'] <= 0) {
            return $day['leave'] ? 'LV' : ($day['holiday'] ? 'H' : null);
        }
        if ($day['attended'] >= $day['held']) {
            return 'P';
        }
        if ($day['attended'] <= 0) {
            return 'A';
        }

        return round($day['attended'] * 100 / $day['held'], 1);
    }

    /**
     * @param  iterable<array{attended: float, held: float, leave: bool, holiday: bool, periods: array<int, string>}>  $days
     * @return array{attended: float, held: float, working: int, percent: float|null}
     */
    public static function total(iterable $days): array
    {
        $attended = 0.0;
        $held = 0.0;
        $working = 0;
        foreach ($days as $day) {
            $attended += $day['attended'];
            $held += $day['held'];
            $working += $day['held'] > 0 ? 1 : 0;
        }

        return ['attended' => $attended, 'held' => $held, 'working' => $working, 'percent' => $held > 0 ? round($attended * 100 / $held, 1) : null];
    }

    /**
     * @return array{attended: float, held: float, leave: bool, holiday: bool, periods: array<int, string>}
     */
    private static function blank(): array
    {
        return ['attended' => 0.0, 'held' => 0.0, 'leave' => false, 'holiday' => false, 'periods' => []];
    }

    /**
     * @param  array{attended: float, held: float, leave: bool, holiday: bool, periods: array<int, string>}  $day
     */
    private static function count(array &$day, string $status, float $weight): void
    {
        match ($status) {
            'LV' => $day['leave'] = true,
            'H' => $day['holiday'] = true,
            default => null,
        };

        if ($status === 'LV' || $status === 'H') {
            return;
        }

        $day['held'] += $weight;
        $day['attended'] += match ($status) {
            'P', 'L' => $weight,
            'HD' => $weight / 2,
            default => 0.0,
        };
    }
}
