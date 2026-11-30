<?php

namespace App\Support\Push;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Provider;

/**
 * Push switched off (PUSH_DRIVER=none): the default until a Firebase project
 * and an APNs key exist. In-app and email notifications still work.
 */
class NullPushSender implements Provider, PushSender
{
    use ChecksEnv;

    public static function local(): bool
    {
        return true;
    }

    public function send(array $devices, string $title, string $body): array
    {
        return [];
    }
}
