<?php

namespace App\Support\Push;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Probe;
use App\Support\Integrations\Provider;
use RuntimeException;

/**
 * PUSH_DRIVER=native: Android devices go to FCM, iPhones to APNs. A side
 * with no keys configured is skipped (null), so Android push can run before
 * the Apple Developer account exists.
 */
class NativePushSender implements Provider, PushSender
{
    use ChecksEnv;

    public function __construct(private readonly ?PushSender $android, private readonly ?PushSender $ios) {}

    public static function fromConfig(): self
    {
        return new self(
            config('communication.push.fcm.credentials') ? FcmPushSender::fromConfig() : null,
            config('communication.push.apns.key') ? ApnsPushSender::fromConfig() : null,
        );
    }

    public function send(array $devices, string $title, string $body): array
    {
        $gone = [];
        foreach (['android' => $this->android, 'ios' => $this->ios] as $platform => $sender) {
            $mine = array_values(array_filter($devices, fn (array $d) => $d['platform'] === $platform));
            if ($mine !== [] && $sender !== null) {
                $gone = [...$gone, ...$sender->send($mine, $title, $body)];
            }
        }

        return $gone;
    }

    public static function env(): array
    {
        return [
            'FCM_CREDENTIALS' => 'communication.push.fcm.credentials',
            'APNS_KEY' => 'communication.push.apns.key',
            'APNS_KEY_ID' => 'communication.push.apns.key_id',
            'APNS_TEAM_ID' => 'communication.push.apns.team_id',
            'APNS_BUNDLE_ID' => 'communication.push.apns.bundle_id',
        ];
    }

    /**
     * Ready when either side is complete: FCM alone (Android only) or the
     * four APNs keys (iPhone only).
     *
     * @return list<string>
     */
    public static function missing(): array
    {
        $all = array_keys(self::env());
        $empty = array_values(array_filter($all, fn (string $name) => in_array(config(self::env()[$name]), [null, ''], true)));
        $fcmReady = ! in_array('FCM_CREDENTIALS', $empty, true);
        $apnsReady = array_intersect(['APNS_KEY', 'APNS_KEY_ID', 'APNS_TEAM_ID', 'APNS_BUNDLE_ID'], $empty) === [];

        return $fcmReady || $apnsReady ? [] : $empty;
    }

    /** Each configured side signs in; no device gets anything. */
    public static function probe(): Probe
    {
        $results = [];
        try {
            if (config('communication.push.fcm.credentials')) {
                $results['FCM'] = FcmPushSender::fromConfig()->probe();
            }
        } catch (RuntimeException $e) {
            // fromConfig()'s own message: names the setting, never its value.
            $results['FCM'] = Probe::fail($e->getMessage());
        }
        try {
            if (config('communication.push.apns.key')) {
                $results['APNs'] = ApnsPushSender::fromConfig()->probe();
            }
        } catch (RuntimeException $e) {
            $results['APNs'] = Probe::fail($e->getMessage());
        }

        $text = implode(' ', array_map(fn (string $side, Probe $p) => "{$side}: {$p->message}", array_keys($results), $results));
        $failed = array_filter($results, fn (Probe $p) => $p->result === 'fail') !== [];

        return $failed ? Probe::fail($text) : Probe::ok($text);
    }
}
