<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\Tenancy\Domain\DefaultConfig;
use App\Modules\Timetable\Models\Timetable;
use App\Support\Http\ApiException;
use App\Support\Tenancy\TenantContext;

/**
 * A school config save may not take away a bell period that a timetable of
 * this year (draft or published) still uses: its lessons would have no
 * time, and the week, cover and clash checks would skip them. Registered
 * in config('tenancy.config_validators') by the timetable module.
 */
class BellsInUse
{
    /**
     * @param  array<string, mixed>  $body  the config about to be saved
     */
    public function validate(array $body): void
    {
        if (! app(TenantContext::class)->has()) {
            return;
        }
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear) {
            return;
        }

        $bells = (array) ($body['policies']['timetable']['bells'] ?? []);
        $periodsOf = function (?string $wing) use ($bells): array {
            $list = (array) ($bells[(string) $wing] ?? $bells['default'] ?? DefaultConfig::bells());

            return array_map(fn ($b) => (int) ($b['period'] ?? 0), $list);
        };

        foreach (Timetable::query()->where('year_id', (string) $year->getKey())->get() as $timetable) {
            $have = $periodsOf($timetable->wing);
            foreach ($timetable->slots as $slot) {
                if (! in_array((int) $slot['period'], $have, true)) {
                    $message = "Period {$slot['period']} is used by {$timetable->section_label}'s timetable (version {$timetable->version}). Keep it, or change that timetable first.";
                    throw new ApiException('bell_in_use', $message, 422, ['section' => $timetable->section_label, 'period' => (int) $slot['period'], 'version' => $timetable->version]);
                }
            }
        }
    }
}
