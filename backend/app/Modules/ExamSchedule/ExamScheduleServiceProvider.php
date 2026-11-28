<?php

namespace App\Modules\ExamSchedule;

use App\Modules\ExamSchedule\Models\ExamSlot;
use App\Modules\ExamSchedule\Policies\ExamSchedulePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The exam date sheet (date, time and room per paper, clashes refused,
 * published per class) and invigilation duties.
 */
class ExamScheduleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(ExamSlot::class, ExamSchedulePolicy::class);
    }
}
