<?php

namespace App\Modules\Timetable;

use App\Modules\Timetable\Domain\BellsInUse;
use App\Modules\Timetable\Domain\SectionSubject;
use App\Modules\Timetable\Models\Timetable;
use App\Modules\Timetable\Policies\TimetablePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Timetable and substitution: bell schedule, section timetables (drafts,
 * publishing, versions), clash and load checks, arrangement periods for
 * staff on leave and the arrangement report.
 */
class TimetableServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config(['tenancy.config_validators' => [...(array) config('tenancy.config_validators', []), BellsInUse::class]]);
    }

    public function boot(): void
    {
        Gate::policy(Timetable::class, TimetablePolicy::class);
        Gate::policy(SectionSubject::class, TimetablePolicy::class);
    }
}
