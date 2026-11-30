<?php

namespace App\Modules\Integrations\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The console's "Send test" for email: goes only to the signed-in admin. */
class IntegrationTestMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $adminName, public readonly string $driver) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Campus TAB: test email');
    }

    public function content(): Content
    {
        $name = e($this->adminName);
        $driver = e($this->driver);

        return new Content(htmlString: <<<HTML
            <p>Hello {$name},</p>
            <p>This is a test email from the Campus TAB platform console, sent through the <strong>{$driver}</strong> mailer. If you can read it, email works.</p>
            <p>You asked for it from the Integrations page; nobody else received it.</p>
            HTML);
    }
}
