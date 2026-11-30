<?php

namespace App\Support\Sms;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Provider;

/** Test driver: keeps every message so a test can read the OTP. */
class ArraySmsSender implements Provider, SmsSender
{
    use ChecksEnv;

    /** @var list<array{to: string, message: string, type: string}> */
    public array $messages = [];

    public static function local(): bool
    {
        return true;
    }

    public function send(string $to, string $message, string $type = ''): void
    {
        $this->messages[] = ['to' => $to, 'message' => $message, 'type' => $type];
    }

    public function lastTo(string $to): ?string
    {
        foreach (array_reverse($this->messages) as $sms) {
            if ($sms['to'] === $to) {
                return $sms['message'];
            }
        }

        return null;
    }
}
