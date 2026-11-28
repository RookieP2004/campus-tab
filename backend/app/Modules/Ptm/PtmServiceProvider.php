<?php

namespace App\Modules\Ptm;

use App\Modules\Ptm\Models\PtmMeeting;
use App\Modules\Ptm\Policies\PtmPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Parent-teacher meetings: meetings, teachers' slots, parents' bookings,
 * reminders, attendance and the Principal's summary.
 */
class PtmServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(PtmMeeting::class, PtmPolicy::class);
    }
}
