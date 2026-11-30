<?php

namespace App\Support\Integrations\Mail;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Probe;
use App\Support\Integrations\Provider;
use Throwable;

/**
 * MAIL_MAILER=ses: Amazon SES through its API, with Laravel's ses transport
 * and the AWS SDK (aws/aws-sdk-php, in composer.json). SES's SMTP interface
 * with MAIL_MAILER=smtp works too.
 *
 * Live check: reads the account's sending quota. No email.
 */
class SesMail implements Provider
{
    use ChecksEnv;

    private const CLIENT = 'Aws\Ses\SesClient';

    public static function env(): array
    {
        return [
            'AWS_ACCESS_KEY_ID' => 'services.ses.key',
            'AWS_SECRET_ACCESS_KEY' => 'services.ses.secret',
            'AWS_DEFAULT_REGION' => 'services.ses.region',
            'MAIL_FROM_ADDRESS' => 'mail.from.address',
        ];
    }

    public static function missingPackages(): array
    {
        return class_exists(self::CLIENT) ? [] : ['aws/aws-sdk-php'];
    }

    public static function probe(): Probe
    {
        $class = self::CLIENT;

        try {
            $client = new $class([
                'version' => 'latest',
                'region' => (string) config('services.ses.region'),
                'credentials' => ['key' => (string) config('services.ses.key'), 'secret' => (string) config('services.ses.secret')],
            ]);
            call_user_func([$client, 'getSendQuota']);
        } catch (Throwable) {
            return Probe::fail('Amazon SES refused the keys or could not be reached.');
        }

        return Probe::ok('Signed in to Amazon SES and read the sending quota (no email sent).');
    }
}
