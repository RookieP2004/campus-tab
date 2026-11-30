<?php

namespace App\Support\Integrations\Mail;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Provider;

/** MAIL_MAILER=log: emails go to storage/logs (development). */
class LogMail implements Provider
{
    use ChecksEnv;

    public static function local(): bool
    {
        return true;
    }
}
