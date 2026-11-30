<?php

namespace App\Support\Sms;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Probe;
use App\Support\Integrations\Provider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * SMS_DRIVER=msg91: MSG91 (India), through Laravel's HTTP client.
 *
 * Indian operators deliver only messages that match a DLT-registered
 * template sent under a registered sender id (header). So every send names
 * the DLT sender id (MSG91_SENDER_ID) and the DLT template id of its message
 * type (MSG91_TEMPLATE_<TYPE>, see SmsSender::TYPES); the text must match
 * that template, its variables filled in. See
 * docs/report/how-to/third-party-keys.md for the DLT steps.
 *
 *  - Send: POST {base}/api/v2/sendsms, the auth key in the `authkey`
 *    header (never in the URL), route 4 (transactional).
 *  - Live check: GET {base}/api/balance.json reads the SMS balance, the
 *    auth key again in the `authkey` header. Nothing is sent to anybody.
 *
 * Neither the auth key nor the message text (it can hold an OTP) is ever
 * logged; a refusal logs only the HTTP status and the message type.
 */
class Msg91SmsSender implements Provider, SmsSender
{
    use ChecksEnv;

    public static function env(): array
    {
        $env = [
            'MSG91_AUTH_KEY' => 'services.sms.msg91.auth_key',
            'MSG91_SENDER_ID' => 'services.sms.msg91.sender_id',
        ];
        foreach (SmsSender::TYPES as $type) {
            $env[self::templateEnv($type)] = 'services.sms.msg91.templates.'.$type;
        }

        return $env;
    }

    public static function templateEnv(string $type): string
    {
        return 'MSG91_TEMPLATE_'.strtoupper($type);
    }

    public function send(string $to, string $message, string $type = ''): void
    {
        $template = (string) config('services.sms.msg91.templates.'.$type, '');

        if ($template === '') {
            throw new RuntimeException('No DLT template id for SMS type ['.($type === '' ? 'none given' : $type).']. Set '.($type === '' ? 'a type on the send' : self::templateEnv($type)).'.');
        }

        $c = (array) config('services.sms.msg91');

        try {
            $response = Http::withHeaders(['authkey' => (string) ($c['auth_key'] ?? '')])
                ->acceptJson()
                ->timeout((int) ($c['timeout'] ?? 10))
                ->post(self::base().'/api/v2/sendsms', [
                    'sender' => (string) ($c['sender_id'] ?? ''),
                    'route' => (string) ($c['route'] ?? '4'),
                    'country' => (string) ($c['country'] ?? '91'),
                    'DLT_TE_ID' => $template,
                    'unicode' => preg_match('/[^\x00-\x7F]/', $message) === 1 ? 1 : 0,
                    'sms' => [['message' => $message, 'to' => [self::digits($to)]]],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('MSG91 could not be reached.');
        }

        if (! $response->successful() || $response->json('type') === 'error') {
            Log::warning('MSG91 refused an SMS', ['status' => $response->status(), 'type' => $type]);

            throw new RuntimeException('MSG91 refused the SMS (HTTP '.$response->status().').');
        }
    }

    public static function probe(): Probe
    {
        try {
            $response = Http::withHeaders(['authkey' => (string) config('services.sms.msg91.auth_key')])
                ->acceptJson()->timeout((int) config('services.sms.msg91.timeout', 10))
                ->get(self::base().'/api/balance.json', [
                    'type' => (string) config('services.sms.msg91.route', '4'),
                ]);
        } catch (ConnectionException) {
            return Probe::fail('MSG91 could not be reached.');
        }

        if (! $response->successful() || ! is_numeric(trim($response->body(), " \"\n"))) {
            return Probe::fail('MSG91 refused the auth key (HTTP '.$response->status().').');
        }

        return Probe::ok('Signed in to MSG91 and read the SMS balance (no SMS sent).');
    }

    /** +91 98xxx xxxxx → 9198xxxxxxxx (country code kept, as MSG91 expects). */
    private static function digits(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }

    private static function base(): string
    {
        return rtrim((string) config('services.sms.msg91.base_url', 'https://api.msg91.com'), '/');
    }
}
