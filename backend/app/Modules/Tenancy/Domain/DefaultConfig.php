<?php

namespace App\Modules\Tenancy\Domain;

use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Str;

/**
 * The first config version a school gets when it is activated. Values follow
 * the example in docs/BLUEPRINT.md; the setup wizard (Phase 2) changes them.
 */
class DefaultConfig
{
    /**
     * @param  list<string>  $licensedModules
     * @return array<string, mixed>
     */
    public static function for(Tenant $tenant, array $licensedModules): array
    {
        $modules = [];

        foreach (config('licensing.modules') as $module) {
            $modules[$module] = in_array($module, $licensedModules, true);
        }

        return [
            'school' => [
                'name' => $tenant->name,
                'short_name' => Str::limit(Str::before($tenant->code, '-'), 20, ''),
                'logo_url' => null,
                'board' => 'CBSE',
                'affiliation_no' => null,
            ],
            'branding' => ['accent' => '#0F766E'],
            'locale' => [
                'default_language' => 'en',
                'featured_languages' => ['en', 'hi'],
                'timezone' => 'Asia/Kolkata',
                'date_format' => 'DD-MM-YYYY',
            ],
            'academic' => ['year_start_month' => 4, 'terms' => ['Term 1', 'Term 2']],
            'modules' => $modules,
            // Parent logins are made at admission for every guardian with a phone (ParentLogins).
            'sign_in' => ['methods' => ['password', 'parent_otp'], 'automatic_parent_logins' => true],
            'policies' => [
                'attendance' => [
                    // New schools take attendance by period; an existing school keeps its own setting.
                    'student_mode' => 'period', 'edit_window_hours' => 4, 'min_percent_alert' => 75,
                    // Days a missed register can still be entered from paper by the teacher.
                    'late_entry_days' => 7, 'school_starts_at' => '08:00', 'periods_per_day' => 8, 'half_day_periods' => 4,
                    'staff' => ['late_after' => '08:15', 'geofence' => ['enabled' => false]],
                ],
                'leave' => ['chain' => ['clerk', 'principal'], 'clerk_can_reject' => false, 'remind_after_hours' => 24, 'escalate_after_hours' => 48, 'student_principal_after_days' => 3],
                'marks' => ['auto_publish_class_tests' => true, 'class_teacher_can_enter' => false],
                // chief_alert_paise: a waiver, rebate or scholarship above this (paise) alerts the Chief.
                'fees' => ['gateway' => 'none', 'waiver_by' => 'principal', 'receipt_prefix' => null, 'chief_alert_paise' => 500000],
                // Scheduling: Monday to Saturday, eight 40-minute periods with breaks
                // after the 3rd (15 min) and 5th (30 min); a wing may get its own bells.
                'timetable' => ['days' => [1, 2, 3, 4, 5, 6], 'bells' => ['default' => DefaultConfig::bells()], 'max_periods_per_day' => 6, 'max_periods_per_week' => 30],
                'ptm' => ['change_cutoff_hours' => 24, 'remind_before_hours' => 24],
                'exam_schedule' => ['max_duties_per_day' => 2],
            ],
        ];
    }

    /**
     * The starter bell schedule: periods 1-8 from 08:00.
     *
     * @return list<array{period: int, starts: string, ends: string}>
     */
    public static function bells(): array
    {
        $times = [['08:00', '08:40'], ['08:40', '09:20'], ['09:20', '10:00'], ['10:15', '10:55'], ['10:55', '11:35'], ['12:05', '12:45'], ['12:45', '13:25'], ['13:25', '14:05']];

        return array_map(fn (array $t, int $i) => ['period' => $i + 1, 'starts' => $t[0], 'ends' => $t[1]], $times, array_keys($times));
    }
}
