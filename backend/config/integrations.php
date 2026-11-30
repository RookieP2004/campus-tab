<?php

use App\Modules\Fees\Domain\Gateway\FakeGateway;
use App\Modules\Fees\Domain\Gateway\RazorpayGateway;
use App\Support\Integrations\Mail\ArrayMail;
use App\Support\Integrations\Mail\LogMail;
use App\Support\Integrations\Mail\SesMail;
use App\Support\Integrations\Mail\SmtpMail;
use App\Support\Integrations\Storage\LocalDisk;
use App\Support\Integrations\Storage\S3Disk;
use App\Support\Push\ArrayPushSender;
use App\Support\Push\LogPushSender;
use App\Support\Push\NativePushSender;
use App\Support\Push\NullPushSender;
use App\Support\Sms\ArraySmsSender;
use App\Support\Sms\LogSmsSender;
use App\Support\Sms\Msg91SmsSender;

/*
| Outside services: one entry per service, one line per driver. Read by
| App\Support\Integrations\Integrations, `php artisan integrations:check`
| and the console's Integrations page. See
| docs/report/how-to/third-party-keys.md.
|
| Adding a provider later (another SMS company, WhatsApp): write one class
| that implements the service's contract (SMS: App\Support\Sms\SmsSender)
| and App\Support\Integrations\Provider, add one line under `drivers`, and
| put its keys in config/services.php from env(). Nothing else changes.
|
| Keys come only from the server's .env. The schools' own Razorpay keys are
| not here: each school enters them in the app, stored encrypted
| (gateway_accounts).
|
|   driver_config  the config key holding the chosen driver (null: none,
|                  every driver this server may use is listed)
|   driver_env     the .env name behind it, for messages
|   default        the driver when the setting is empty: in local/testing,
|                  and elsewhere (null there: it must be set)
|   dev_only       drivers refused outside local and testing
|   test_send      the console may send a test to the signed-in admin
*/

return [

    'services' => [

        'sms' => [
            'label' => 'SMS',
            'driver_config' => 'services.sms.driver',
            'driver_env' => 'SMS_DRIVER',
            'default' => ['local' => 'log', 'other' => null],
            'dev_only' => ['log', 'array'],
            'test_send' => true,
            'drivers' => [
                'log' => LogSmsSender::class,
                'array' => ArraySmsSender::class,
                'msg91' => Msg91SmsSender::class,
            ],
        ],

        'mail' => [
            'label' => 'Email',
            'driver_config' => 'mail.default',
            'driver_env' => 'MAIL_MAILER',
            // log/array would put password and sign-in links in storage/logs
            // or nowhere: development and tests only, refused on every send.
            'default' => ['local' => 'log', 'other' => null],
            'dev_only' => ['log', 'array'],
            'test_send' => true,
            'drivers' => [
                'log' => LogMail::class,
                'array' => ArrayMail::class,
                'smtp' => SmtpMail::class,
                'ses' => SesMail::class,
            ],
        ],

        'storage' => [
            'label' => 'File storage',
            'driver_config' => 'filesystems.files_disk',
            'driver_env' => 'FILES_DISK',
            'default' => ['local' => 'local', 'other' => 'local'],
            'dev_only' => [],
            'note' => 'Private files are served only through the API\'s short-lived signed links, never a public bucket address.',
            'drivers' => [
                'local' => LocalDisk::class,
                's3' => S3Disk::class,
            ],
        ],

        'push' => [
            'label' => 'Push notifications',
            'driver_config' => 'communication.push_driver',
            'driver_env' => 'PUSH_DRIVER',
            'default' => ['local' => 'log', 'other' => 'none'],
            'dev_only' => ['log', 'array'],
            'drivers' => [
                'log' => LogPushSender::class,
                'array' => ArrayPushSender::class,
                'none' => NullPushSender::class,
                'native' => NativePushSender::class,
            ],
        ],

        'payments' => [
            'label' => 'Online fee payments',
            'driver_config' => null,
            'dev_only' => ['fake'],
            'note' => 'Each school enters its own Razorpay keys in the app (stored encrypted); live keys are accepted only when RAZORPAY_LIVE_ENABLED is true.',
            'drivers' => [
                'razorpay' => RazorpayGateway::class,
                'fake' => FakeGateway::class,
            ],
        ],

    ],

    // Console test sends (to the signed-in admin only) and live checks, per admin.
    'console' => [
        'test_sends_per_10_minutes' => 3,
        'live_checks_per_10_minutes' => 6,
    ],

];
