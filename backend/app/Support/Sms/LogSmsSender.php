<?php

namespace App\Support\Sms;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Provider;
use Illuminate\Support\Facades\Log;

/** Development driver: the message, OTPs included, goes to storage/logs. */
class LogSmsSender implements Provider, SmsSender
{
    use ChecksEnv;

    public static function local(): bool
    {
        return true;
    }

    public function send(string $to, string $message, string $type = ''): void
    {
        Log::info('SMS (log driver)', ['to' => $to, 'type' => $type, 'message' => $message]);
    }
}
