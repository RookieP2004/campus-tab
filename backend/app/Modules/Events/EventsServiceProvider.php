<?php

namespace App\Modules\Events;

use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Events\Policies\EventPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The school calendar: holidays, exam dates and events with an audience,
 * approval of events that close the school, and .ics downloads.
 */
class EventsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(SchoolEvent::class, EventPolicy::class);
    }
}
