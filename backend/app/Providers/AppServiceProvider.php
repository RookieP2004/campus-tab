<?php

namespace App\Providers;

use App\Support\Integrations\Integrations;
use App\Support\Sms\SmsSender;
use App\Support\Uploads\ClamAvScanner;
use App\Support\Uploads\FakeVirusScanner;
use App\Support\Uploads\OffVirusScanner;
use App\Support\Uploads\VirusScanner;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Server;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /** SMS drivers that only write locally; never allowed outside development and tests. */
    public const DEV_SMS_DRIVERS = ['log', 'array'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // SMS_DRIVER, through the integrations registry (config/integrations.php).
        $this->app->singleton(SmsSender::class, function (): SmsSender {
            $sender = $this->app->make(Integrations::class)->make('sms');

            return $sender instanceof SmsSender ? $sender : throw new RuntimeException('The SMS_DRIVER class does not implement SmsSender.');
        });

        $this->app->singleton(VirusScanner::class, function (): VirusScanner {
            $driver = (string) config('uploads.scanner');
            if ($driver === 'fake' && ! $this->app->environment('testing')) {
                throw new RuntimeException('VIRUS_SCAN_DRIVER=fake is allowed only in tests.');
            }

            // `off` (no scanning) is for a demo PC without Docker only: anywhere else it is refused, like the log mailer.
            if ($driver === 'off' && ! $this->app->environment('local')) {
                throw new RuntimeException('VIRUS_SCAN_DRIVER [off] is allowed only when APP_ENV=local. Run ClamAV and use VIRUS_SCAN_DRIVER=clamav for '.$this->app->environment().'.');
            }

            return match ($driver) {
                'off' => new OffVirusScanner,
                'fake' => new FakeVirusScanner,
                'clamav' => new ClamAvScanner((string) config('uploads.clamav.host'), (int) config('uploads.clamav.port'), (float) config('uploads.clamav.timeout')),
                default => throw new RuntimeException("Unknown VIRUS_SCAN_DRIVER [{$driver}]."),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Outside development and tests a missing or local-only SMS driver is a
        // configuration error, raised at start-up: never a silent fallback.
        if (! $this->app->environment('local', 'testing')) {
            self::smsDriver();
        }

        // MAIL_MAILER: the log and array mailers are for development and tests
        // only (config/integrations.php); elsewhere every send is refused, so a
        // password or sign-in link never lands in storage/logs.
        Event::listen(MessageSending::class, function (): void {
            if (! $this->app->environment('local', 'testing')) {
                $this->app->make(Integrations::class)->driverName('mail');
            }
        });

        // Public branding for the sign-in screen.
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        // Licence activation: strict, since it is unauthenticated and sends OTPs.
        RateLimiter::for('activation', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Platform console sign-in, step-up and recovery codes.
        RateLimiter::for('console', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        // The OpenAPI spec (packages/api/openapi.json) must come out the same on
        // every machine, so the CI drift check works: a fixed relative server.
        Scramble::afterOpenApiGenerated(function (OpenApi $openApi): void {
            $openApi->servers = [new Server('/api/v1')];
        });
    }

    /**
     * The SMS driver to use. In local and testing an unset driver means
     * `log`; anywhere else it must be set, and `log`/`array` are refused.
     */
    public static function smsDriver(): string
    {
        return app(Integrations::class)->driverName('sms');
    }
}
