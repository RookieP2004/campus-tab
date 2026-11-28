<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\Attendance\Domain\AttendanceSettings;
use App\Modules\Tenancy\Domain\DefaultConfig;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use Carbon\CarbonImmutable;

/**
 * The timetable part of the school config (policies.timetable): school
 * days, the bell schedule by wing and the teacher load limits. A wing with
 * no bells of its own rings the "default" ones.
 */
class TimetableSettings
{
    public function __construct(
        private readonly SchoolConfigService $configs,
        private readonly AttendanceSettings $attendance,
    ) {}

    /**
     * @return array{days: list<int>, bells: array<string, list<array{period: int, starts: string, ends: string}>>, max_periods_per_day: int, max_periods_per_week: int}
     */
    public function all(): array
    {
        $t = (array) ($this->configs->current()->body['policies']['timetable'] ?? []);
        $bells = (array) ($t['bells'] ?? []);
        $bells['default'] ??= DefaultConfig::bells();

        $clean = [];
        foreach ($bells as $wing => $periods) {
            $list = array_map(fn (array $p) => ['period' => (int) $p['period'], 'starts' => (string) $p['starts'], 'ends' => (string) $p['ends']], (array) $periods);
            usort($list, fn ($a, $b) => $a['period'] <=> $b['period']);
            $clean[(string) $wing] = $list;
        }

        return [
            'days' => array_values(array_map('intval', (array) ($t['days'] ?? [1, 2, 3, 4, 5, 6]))),
            'bells' => $clean,
            'max_periods_per_day' => (int) ($t['max_periods_per_day'] ?? 6),
            'max_periods_per_week' => (int) ($t['max_periods_per_week'] ?? 30),
        ];
    }

    /**
     * @return list<array{period: int, starts: string, ends: string}>
     */
    public function bellsFor(?string $wing): array
    {
        $bells = $this->all()['bells'];

        return $bells[(string) $wing] ?? $bells['default'];
    }

    /**
     * @return array{period: int, starts: string, ends: string}|null
     */
    public function bell(?string $wing, int $period): ?array
    {
        foreach ($this->bellsFor($wing) as $bell) {
            if ($bell['period'] === $period) {
                return $bell;
            }
        }

        return null;
    }

    public function now(): CarbonImmutable
    {
        return $this->attendance->now();
    }

    public function today(): string
    {
        return $this->attendance->today();
    }

    public static function overlaps(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        return $aStart < $bEnd && $bStart < $aEnd;
    }
}
