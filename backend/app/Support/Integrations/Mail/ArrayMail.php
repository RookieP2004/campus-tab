<?php

namespace App\Support\Integrations\Mail;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Provider;

/** MAIL_MAILER=array: emails stay in memory (tests). */
class ArrayMail implements Provider
{
    use ChecksEnv;

    public static function local(): bool
    {
        return true;
    }
}
