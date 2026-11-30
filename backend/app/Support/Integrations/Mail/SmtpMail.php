<?php

namespace App\Support\Integrations\Mail;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Probe;
use App\Support\Integrations\Provider;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/**
 * MAIL_MAILER=smtp: any SMTP server (Mailpit in development; Amazon SES's
 * SMTP interface, Zoho, Google Workspace and the like in production).
 * MAIL_USERNAME and MAIL_PASSWORD are needed by most servers but not by
 * Mailpit, so they are not listed as required.
 *
 * Live check: connects, says EHLO and signs in, then quits. No email.
 */
class SmtpMail implements Provider
{
    use ChecksEnv;

    public static function env(): array
    {
        return [
            'MAIL_HOST' => 'mail.mailers.smtp.host',
            'MAIL_PORT' => 'mail.mailers.smtp.port',
            'MAIL_FROM_ADDRESS' => 'mail.from.address',
        ];
    }

    public static function probe(): Probe
    {
        $transport = Mail::mailer('smtp')->getSymfonyTransport();

        if (! $transport instanceof SmtpTransport) {
            return Probe::skipped('The smtp mailer is not an SMTP transport.');
        }

        try {
            $transport->start();
            $transport->stop();
        } catch (TransportExceptionInterface) {
            return Probe::fail('Could not connect or sign in to the SMTP server.');
        }

        return Probe::ok('Connected and signed in to the SMTP server (no email sent).');
    }
}
