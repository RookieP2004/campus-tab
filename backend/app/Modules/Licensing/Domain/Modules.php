<?php

namespace App\Modules\Licensing\Domain;

use App\Modules\Licensing\Models\Licence;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Support\Tenancy\TenantContext;

/**
 * Which licensable modules the current school may use: a module works only
 * when the licence includes it AND the school's config has it switched on.
 * The `module:<name>` middleware uses it for every route; other modules ask
 * it before reaching into an optional one (for example the leave cover list
 * uses the timetable only when the timetable module is on).
 */
class Modules
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SchoolConfigService $configs,
    ) {}

    public function enabled(string $module, ?Licence $licence = null): bool
    {
        $licence ??= Licence::currentFor($this->context->require());

        return $licence instanceof Licence
            && in_array($module, $licence->licensedModules(), true)
            && (bool) ($this->configs->current()->body['modules'][$module] ?? false);
    }

    /**
     * @return list<string> the modules the school may use now
     */
    public function enabledList(): array
    {
        $licence = Licence::currentFor($this->context->require());

        return array_values(array_filter((array) config('licensing.modules'), fn (string $m) => $this->enabled($m, $licence)));
    }

    /**
     * @return list<string> the modules the licence includes, on or off
     */
    public function licensed(): array
    {
        return array_values(array_intersect((array) config('licensing.modules'), Licence::currentFor($this->context->require())?->licensedModules() ?? []));
    }
}
