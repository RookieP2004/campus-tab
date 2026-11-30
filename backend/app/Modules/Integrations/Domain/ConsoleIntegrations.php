<?php

namespace App\Modules\Integrations\Domain;

use App\Modules\Audit\Domain\PlatformAuditRecorder;
use App\Modules\Identity\Models\PlatformAdmin;
use App\Modules\Integrations\Mail\IntegrationTestMail;
use App\Modules\Licensing\Domain\ActivationService;
use App\Support\Http\ApiException;
use App\Support\Integrations\Integrations;
use App\Support\Sms\SmsSender;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The console's Integrations page: the same status as
 * `php artisan integrations:check`, read-only, and a "Send test" for SMS
 * and email.
 *
 * A test goes ONLY to the signed-in admin's own email or mobile number
 * (the account's, set on the server); the request cannot name a recipient.
 * Each test and each live check is in the platform audit log, and both are
 * limited per admin.
 */
class ConsoleIntegrations
{
    public const CHANNELS = ['sms', 'mail'];

    public function __construct(
        private readonly Integrations $integrations,
        private readonly PlatformAuditRecorder $audit,
    ) {}

    /**
     * @return array{services: list<array<string, mixed>>, recipient: array{email: string|null, phone: string|null}, live: bool, checked_at: string}
     */
    public function status(PlatformAdmin $admin, bool $live): array
    {
        if ($live) {
            $this->limit('integrations-live:'.$admin->getKey(), (int) config('integrations.console.live_checks_per_10_minutes', 6));
        }

        $rows = $this->integrations->status($live);

        if ($live) {
            $this->audit->record('integrations.live_checked', $admin, meta: [
                'services' => array_values(array_unique(array_column($rows, 'service'))),
                'failed' => array_values(array_map(fn (array $r) => $r['service'].':'.$r['driver'], array_filter($rows, fn (array $r) => ($r['live']['result'] ?? null) === 'fail'))),
                'via' => 'console',
            ]);
        }

        return [
            'services' => $rows,
            'recipient' => $this->recipient($admin),
            'live' => $live,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Sends one test message to the admin's own address.
     *
     * @return array{channel: string, driver: string, to: string}
     */
    public function sendTest(PlatformAdmin $admin, string $channel): array
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new ApiException('not_found', 'Not found.', 404);
        }

        $to = $channel === 'sms' ? $admin->phone : $admin->email;
        if (! is_string($to) || $to === '') {
            throw new ApiException('integration_test_no_recipient', $channel === 'sms'
                ? 'Your console account has no mobile number. Ask someone with server access to run: php artisan platform:admin-phone <your email> <number>.'
                : 'Your console account has no email address, so there is nowhere to send the test.', 422);
        }

        $this->limit('integrations-test:'.$admin->getKey(), (int) config('integrations.console.test_sends_per_10_minutes', 3));

        try {
            $driver = $this->integrations->driverName($channel);
        } catch (Throwable $e) {
            throw new ApiException('integration_misconfigured', $e->getMessage(), 422);
        }

        $masked = (string) ($channel === 'sms' ? ActivationService::maskPhone($to) : ActivationService::maskEmail($to));
        $sent = true;

        try {
            if ($channel === 'sms') {
                app(SmsSender::class)->send($to, 'Campus TAB test message from the platform console. If you got this, SMS works.', SmsSender::INTEGRATION_TEST);
            } else {
                Mail::to($to)->send(new IntegrationTestMail($admin->name, $driver));
            }
        } catch (Throwable $e) {
            $sent = false;
            // The class only: a provider's message can carry a URL with a key.
            Log::warning('Integration test send failed', ['channel' => $channel, 'driver' => $driver, 'error' => $e::class]);
        }

        $this->audit->record('integrations.test_sent', $admin, entity: 'platform_admins', entityId: (string) $admin->getKey(), meta: [
            'channel' => $channel,
            'driver' => $driver,
            'to' => $masked,
            'result' => $sent ? 'sent' : 'failed',
        ]);

        if (! $sent) {
            throw new ApiException('integration_test_failed', 'The provider did not accept the test. Run php artisan integrations:check --live on the server for details.', 502);
        }

        return ['channel' => $channel, 'driver' => $driver, 'to' => $masked];
    }

    /** @return array{email: string|null, phone: string|null} */
    private function recipient(PlatformAdmin $admin): array
    {
        return ['email' => ActivationService::maskEmail($admin->email), 'phone' => ActivationService::maskPhone($admin->phone)];
    }

    private function limit(string $key, int $max): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ApiException('integration_rate_limited', 'Too many tries. Wait a few minutes and try again.', 429, ['retry_after' => RateLimiter::availableIn($key)]);
        }

        RateLimiter::hit($key, 600);
    }
}
