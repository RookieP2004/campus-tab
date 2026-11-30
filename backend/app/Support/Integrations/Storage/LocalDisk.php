<?php

namespace App\Support\Integrations\Storage;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Provider;

/** FILES_DISK=local: files on the server's own disk (storage/app/private). */
class LocalDisk implements Provider
{
    use ChecksEnv;

    public static function local(): bool
    {
        return true;
    }
}
