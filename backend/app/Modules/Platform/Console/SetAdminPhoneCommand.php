<?php

namespace App\Modules\Platform\Console;

use App\Modules\Audit\Domain\PlatformAuditRecorder;
use App\Modules\Identity\Domain\ParentOtpSignIn;
use App\Modules\Identity\Models\PlatformAdmin;
use App\Modules\Licensing\Domain\ActivationService;
use Illuminate\Console\Command;

/**
 * Sets a platform admin's own mobile number, on the server only (like
 * creating the account). The console's "Send test" for SMS goes to this
 * number and nowhere else; the console itself cannot change it.
 *
 *   php artisan platform:admin-phone admin@campustab.test +919800000000
 *   php artisan platform:admin-phone admin@campustab.test --clear
 */
class SetAdminPhoneCommand extends Command
{
    protected $signature = 'platform:admin-phone
        {email : The admin\'s work email}
        {phone? : Mobile number with country code, e.g. +919800000000}
        {--clear : Remove the number}';

    protected $description = 'Set a platform admin\'s own mobile number (for console SMS tests)';

    public function handle(PlatformAuditRecorder $audit): int
    {
        $admin = PlatformAdmin::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();

        if (! $admin instanceof PlatformAdmin) {
            $this->error('No platform admin has this email.');

            return self::FAILURE;
        }

        $phone = $this->option('clear') ? null : ParentOtpSignIn::normalisePhone((string) $this->argument('phone'));

        if ($phone !== null && preg_match('/^\+[1-9]\d{7,14}$/', $phone) !== 1) {
            $this->error('Give the number with its country code, e.g. +919800000000, or use --clear.');

            return self::FAILURE;
        }

        $before = ['phone' => ActivationService::maskPhone($admin->phone)];
        $admin->forceFill(['phone' => $phone])->save();
        $audit->record('platform_admin.phone_set', null, entity: 'platform_admins', entityId: (string) $admin->getKey(), before: $before, after: ['phone' => ActivationService::maskPhone($phone)]);

        $this->info($phone === null ? 'Number removed.' : 'Number saved: '.ActivationService::maskPhone($phone).'.');

        return self::SUCCESS;
    }
}
