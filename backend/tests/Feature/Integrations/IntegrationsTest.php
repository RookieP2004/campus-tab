<?php

use App\Modules\Audit\Models\PlatformAuditLog;
use App\Modules\Identity\Models\PlatformAdmin;
use App\Modules\Integrations\Domain\ConsoleIntegrations;
use App\Modules\Integrations\Mail\IntegrationTestMail;
use App\Support\Http\ApiException;
use App\Support\Integrations\Integrations;
use App\Support\Sms\Msg91SmsSender;
use App\Support\Sms\SmsSender;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\RefreshMongoDatabase;
use Tests\Concerns\TestData;

uses(RefreshMongoDatabase::class);

/*
| Outside services behind one registry (config/integrations.php):
| integrations:check, the MSG91 driver, the console's Integrations page and
| its test sends. Every key here is a made-up placeholder.
*/

const INTEGRATIONS_CONSOLE = ['Origin' => 'http://127.0.0.1:5174', 'Referer' => 'http://127.0.0.1:5174/'];
const FAKE_MSG91_KEY = 'placeholder-msg91-key-0001';

function msg91Configured(): void
{
    config([
        'services.sms.driver' => 'msg91',
        'services.sms.msg91.auth_key' => FAKE_MSG91_KEY,
        'services.sms.msg91.sender_id' => 'CMPTAB',
        'services.sms.msg91.templates' => array_fill_keys(SmsSender::TYPES, '1107000000000000001'),
    ]);
    app()->forgetInstance(SmsSender::class);
}

function integrationsAdmin(?string $phone = '+919800000555'): PlatformAdmin
{
    $admin = PlatformAdmin::create(['name' => 'Ravi Platform', 'email' => 'ravi@campustab.test', 'phone' => $phone, 'password' => TestData::PASSWORD]);
    $admin->forceFill(['mfa' => ['enabled' => true], 'mfa_secret' => app(Google2FA::class)->generateSecretKey(32)])->save();

    return $admin;
}

function integrationsBrowser(object $test): object
{
    app('auth')->forgetGuards();

    return $test->withHeaders(INTEGRATIONS_CONSOLE)->withCredentials()->withCookie((string) config('session.cookie'), session()->getId());
}

function integrationsSignIn(object $test, PlatformAdmin $admin): void
{
    $challenge = integrationsBrowser($test)->postJson('/api/v1/platform/auth/login', ['email' => $admin->email, 'password' => TestData::PASSWORD])->assertOk()->json('data.challenge');
    $code = app(Google2FA::class)->getCurrentOtp((string) PlatformAdmin::query()->findOrFail($admin->getKey())->mfa_secret);
    integrationsBrowser($test)->postJson('/api/v1/platform/auth/mfa/verify', ['challenge' => $challenge, 'code' => $code])->assertOk();
}

describe('the registry', function () {
    it('names the missing .env keys of the chosen driver and never holds a value', function () {
        config(['services.sms.driver' => 'msg91', 'services.sms.msg91.auth_key' => FAKE_MSG91_KEY, 'services.sms.msg91.sender_id' => null]);

        $sms = collect(app(Integrations::class)->status())->firstWhere('service', 'sms');

        expect($sms['driver'])->toBe('msg91')
            ->and($sms['state'])->toBe('missing')
            ->and($sms['missing'])->toContain('MSG91_SENDER_ID', 'MSG91_TEMPLATE_PARENT_OTP', 'MSG91_TEMPLATE_ACTIVATION_OTP')
            ->and($sms['missing'])->not->toContain('MSG91_AUTH_KEY')
            ->and(json_encode(app(Integrations::class)->status()))->not->toContain(FAKE_MSG91_KEY);
    });

    it('lists every service, with local drivers marked local', function () {
        $rows = collect(app(Integrations::class)->status());

        expect($rows->pluck('service')->unique()->values()->all())->toBe(['sms', 'mail', 'storage', 'push', 'payments'])
            ->and($rows->firstWhere('service', 'sms')['state'])->toBe('local')
            ->and($rows->firstWhere('service', 'mail')['driver'])->toBe('array')
            ->and($rows->where('service', 'payments')->pluck('driver')->all())->toBe(['razorpay', 'fake']);
    });

    it('reports a missing package instead of failing (SES, S3)', function () {
        config(['mail.default' => 'ses', 'filesystems.files_disk' => 's3']);
        $rows = collect(app(Integrations::class)->status());

        if (! class_exists('Aws\\Ses\\SesClient')) {
            expect($rows->firstWhere('service', 'mail')['state'])->toBe('package_missing')
                ->and($rows->firstWhere('service', 'mail')['packages'])->toBe(['aws/aws-sdk-php']);
        }
        if (! class_exists('League\\Flysystem\\AwsS3V3\\AwsS3V3Adapter')) {
            expect($rows->firstWhere('service', 'storage')['packages'])->toBe(['league/flysystem-aws-s3-v3']);
        }
    });

    it('turns a refused driver into an error row, and makes the binding refuse it', function () {
        app()->detectEnvironment(fn () => 'production');
        try {
            config(['services.sms.driver' => 'log']);
            $sms = collect(app(Integrations::class)->status())->firstWhere('service', 'sms');
            expect($sms['state'])->toBe('error')->and($sms['message'])->toContain('allowed only in local and testing')
                ->and(fn () => app(Integrations::class)->make('sms'))->toThrow(RuntimeException::class);

            config(['communication.push_driver' => null]);
            expect(app(Integrations::class)->driverName('push'))->toBe('none');
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    });

    it('builds a new driver from one config line', function () {
        msg91Configured();

        expect(app(SmsSender::class))->toBeInstanceOf(Msg91SmsSender::class);
    });
});

describe('MSG91', function () {
    it('sends with the DLT sender id and the template id of the message type, the key only in a header', function () {
        msg91Configured();
        config(['services.sms.msg91.templates.parent_otp' => '1107000000000000042']);
        Http::fake(['api.msg91.com/api/v2/sendsms' => Http::response(['type' => 'success', 'message' => 'req-1'])]);

        app(SmsSender::class)->send('+91 98000 00111', 'Your Campus TAB sign-in code for Made Up School is 123456.', SmsSender::PARENT_OTP);

        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('authkey', FAKE_MSG91_KEY)
            && ! str_contains($r->url(), FAKE_MSG91_KEY)
            && $r['sender'] === 'CMPTAB'
            && $r['DLT_TE_ID'] === '1107000000000000042'
            && $r['route'] === '4'
            && $r['sms'][0]['to'] === ['919800000111']);
    });

    it('refuses a message type with no template id, and a refusal from MSG91', function () {
        msg91Configured();
        config(['services.sms.msg91.templates.password_changed' => null]);
        Http::fake(['api.msg91.com/*' => Http::response(['type' => 'error', 'message' => 'Invalid template'], 400)]);

        expect(fn () => app(SmsSender::class)->send('+919800000111', 'x', SmsSender::PASSWORD_CHANGED))->toThrow(RuntimeException::class, 'MSG91_TEMPLATE_PASSWORD_CHANGED')
            ->and(fn () => app(SmsSender::class)->send('+919800000111', 'x'))->toThrow(RuntimeException::class, 'No DLT template id')
            ->and(fn () => app(SmsSender::class)->send('+919800000111', 'x', SmsSender::PARENT_OTP))->toThrow(RuntimeException::class, 'HTTP 400');
    });

    it('live-checks with the balance call, which sends nothing', function () {
        msg91Configured();
        Http::fake(['api.msg91.com/api/balance.json*' => Http::sequence()->push('1520', 200)->push('{"msgType":"error"}', 401)]);

        expect(Msg91SmsSender::probe()->result)->toBe('ok')
            ->and(Msg91SmsSender::probe()->result)->toBe('fail');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'sendsms'));
    });
});

describe('integrations:check', function () {
    it('reports driver and missing keys without calling anybody, and fails while keys are missing', function () {
        Http::preventStrayRequests();
        config(['services.sms.driver' => 'msg91', 'services.sms.msg91.auth_key' => FAKE_MSG91_KEY]);

        $code = Artisan::call('integrations:check');
        $out = Artisan::output();

        expect($code)->toBe(1)
            ->and($out)->toContain('msg91')->toContain('missing keys')->toContain('MSG91_SENDER_ID')->toContain('not run (--live)')
            ->and($out)->not->toContain(FAKE_MSG91_KEY);
    });

    it('runs live checks with --live for real drivers only, masks every secret, and audits the run', function () {
        msg91Configured();
        Http::preventStrayRequests();
        Http::fake([
            'api.msg91.com/api/balance.json*' => Http::response('99', 200),
            'api.razorpay.com/*' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR']], 401),
        ]);

        $code = Artisan::call('integrations:check', ['--live' => true, '--json' => true]);
        $out = Artisan::output();
        $rows = collect(json_decode($out, true)['services']);

        expect($code)->toBe(0)
            ->and($rows->firstWhere('service', 'sms')['live']['result'])->toBe('ok')
            ->and($rows->firstWhere('driver', 'razorpay')['live']['result'])->toBe('ok')
            ->and($rows->firstWhere('service', 'mail')['live']['result'])->toBe('skipped')
            ->and($rows->firstWhere('driver', 'fake')['live']['result'])->toBe('skipped')
            ->and($out)->not->toContain(FAKE_MSG91_KEY);
        expect(PlatformAuditLog::query()->where('action', 'integrations.live_checked')->count())->toBe(1);
    });

    it('live-checks native push: Firebase sign-in and an APNs push to a token that cannot exist', function () {
        $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($rsa, $rsaPem);
        $ec = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($ec, $ecPem);
        config([
            'communication.push_driver' => 'native',
            'communication.push.fcm.credentials' => json_encode(['project_id' => 'campus-tab-test', 'client_email' => 'push@campus-tab-test.example', 'private_key' => $rsaPem]),
            'communication.push.apns' => ['key_id' => 'KEY0000001', 'team_id' => 'TEAM000001', 'bundle_id' => 'in.campustab.app', 'key' => $ecPem, 'sandbox' => true],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'placeholder-token', 'expires_in' => 3600]),
            'api.sandbox.push.apple.com/3/device/'.str_repeat('0', 64) => Http::response(['reason' => 'BadDeviceToken'], 400),
        ]);

        Artisan::call('integrations:check', ['--live' => true, '--json' => true, '--service' => ['push']]);
        $push = json_decode(Artisan::output(), true)['services'][0];

        expect($push['state'])->toBe('ready')->and($push['live']['result'])->toBe('ok')
            ->and($push['live']['message'])->toContain('FCM')->toContain('APNs');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'messages:send'));
    });
});

describe('the console Integrations page', function () {
    it('needs a console sign-in', function () {
        $this->withHeaders(INTEGRATIONS_CONSOLE)->getJson('/api/v1/platform/integrations')->assertUnauthorized();
        $this->withHeaders(INTEGRATIONS_CONSOLE)->postJson('/api/v1/platform/integrations/sms/test')->assertUnauthorized();
    });

    it('shows the status read-only, with the admin\'s own recipients masked', function () {
        integrationsSignIn($this, integrationsAdmin());
        config(['services.sms.msg91.auth_key' => FAKE_MSG91_KEY]);

        $data = integrationsBrowser($this)->getJson('/api/v1/platform/integrations')->assertOk()->json('data');

        expect(collect($data['services'])->pluck('service')->unique()->values()->all())->toBe(['sms', 'mail', 'storage', 'push', 'payments'])
            ->and($data['recipient'])->toBe(['email' => 'r***@campustab.test', 'phone' => '*********0555'])
            ->and(json_encode($data))->not->toContain(FAKE_MSG91_KEY);
    });

    it('sends the SMS test only to the signed-in admin\'s own number, whatever the request says, and audits it', function () {
        $admin = integrationsAdmin();
        integrationsSignIn($this, $admin);

        integrationsBrowser($this)->postJson('/api/v1/platform/integrations/sms/test', ['to' => '+919811111111', 'phone' => '+919811111111'])
            ->assertOk()->assertJsonPath('data.to', '*********0555')->assertJsonPath('data.driver', 'array');

        $sms = app(SmsSender::class);
        expect($sms->messages)->toHaveCount(1)
            ->and($sms->messages[0]['to'])->toBe('+919800000555')
            ->and($sms->messages[0]['type'])->toBe(SmsSender::INTEGRATION_TEST);

        $entry = PlatformAuditLog::query()->where('action', 'integrations.test_sent')->firstOrFail();
        expect($entry->meta)->toMatchArray(['channel' => 'sms', 'driver' => 'array', 'to' => '*********0555', 'result' => 'sent'])
            ->and($entry->actor['id'])->toBe((string) $admin->getKey());
    });

    it('sends the email test to the admin\'s own address', function () {
        Mail::fake();
        integrationsSignIn($this, integrationsAdmin());

        integrationsBrowser($this)->postJson('/api/v1/platform/integrations/mail/test', ['to' => 'someone@else.test'])->assertOk();

        Mail::assertSent(IntegrationTestMail::class, fn (IntegrationTestMail $m) => $m->hasTo('ravi@campustab.test') && ! $m->hasTo('someone@else.test'));
        Mail::assertSentCount(1);
    });

    it('refuses an SMS test when the account has no number, and limits tests per admin', function () {
        integrationsSignIn($this, integrationsAdmin(null));
        integrationsBrowser($this)->postJson('/api/v1/platform/integrations/sms/test')->assertStatus(422)->assertJsonPath('error.code', 'integration_test_no_recipient');

        Mail::fake();
        foreach (range(1, 3) as $i) {
            integrationsBrowser($this)->postJson('/api/v1/platform/integrations/mail/test')->assertOk();
        }
        integrationsBrowser($this)->postJson('/api/v1/platform/integrations/mail/test')->assertStatus(429)->assertJsonPath('error.code', 'integration_rate_limited');
        integrationsBrowser($this)->postJson('/api/v1/platform/integrations/whatsapp/test')->assertNotFound();
    });

    it('audits a failed test send and says so without the provider\'s text', function () {
        integrationsSignIn($this, integrationsAdmin());
        msg91Configured();
        Http::fake(['api.msg91.com/*' => Http::response(['type' => 'error', 'message' => 'Authentication failure '.FAKE_MSG91_KEY], 401)]);

        $response = integrationsBrowser($this)->postJson('/api/v1/platform/integrations/sms/test')->assertStatus(502)->assertJsonPath('error.code', 'integration_test_failed');

        expect($response->getContent())->not->toContain(FAKE_MSG91_KEY)
            ->and(PlatformAuditLog::query()->where('action', 'integrations.test_sent')->firstOrFail()->meta['result'])->toBe('failed');
    });

    it('runs the live checks on request, audited', function () {
        integrationsSignIn($this, integrationsAdmin());
        Http::fake(['api.razorpay.com/*' => Http::response([], 401)]);

        $rows = collect(integrationsBrowser($this)->postJson('/api/v1/platform/integrations/live-check')->assertOk()->json('data.services'));

        expect($rows->firstWhere('driver', 'razorpay')['live']['result'])->toBe('ok')
            ->and(PlatformAuditLog::query()->where('action', 'integrations.live_checked')->where('meta.via', 'console')->count())->toBe(1);
    });
});

it('sets an admin\'s own number only from the command line, audited and masked', function () {
    integrationsAdmin(null);

    expect(Artisan::call('platform:admin-phone', ['email' => 'ravi@campustab.test', 'phone' => '+91 98000 00777']))->toBe(0)
        ->and(Artisan::output())->toContain('*********0777')->not->toContain('9800000777');
    expect(PlatformAdmin::query()->firstOrFail()->phone)->toBe('+919800000777')
        ->and(Artisan::call('platform:admin-phone', ['email' => 'ravi@campustab.test', 'phone' => '98000']))->toBe(1);

    $entry = PlatformAuditLog::query()->where('action', 'platform_admin.phone_set')->firstOrFail();
    expect(json_encode($entry->toArray()))->not->toContain('9800000777');
});

describe('mail outside development', function () {
    it('refuses the log and array mailers outside local and testing, in the registry, the check and every send', function () {
        app()->detectEnvironment(fn () => 'production');
        try {
            foreach (['log', 'array'] as $mailer) {
                config(['mail.default' => $mailer]);

                $mail = collect(app(Integrations::class)->status())->firstWhere('service', 'mail');
                expect($mail['state'])->toBe('error')->and($mail['message'])->toContain('MAIL_MAILER')->toContain('allowed only in local and testing');

                expect(Artisan::call('integrations:check', ['--service' => ['mail']]))->toBe(1)
                    ->and(Artisan::output())->toContain('error');

                // A password link must never end up in storage/logs.
                expect(fn () => Mail::raw('Set your password: https://example.test/reset/one-time-token', fn ($m) => $m->to('someone@school.test')))
                    ->toThrow(RuntimeException::class, 'MAIL_MAILER');
            }

            config(['mail.default' => '']);
            expect(fn () => app(Integrations::class)->driverName('mail'))->toThrow(RuntimeException::class, 'MAIL_MAILER is not set');
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            config(['mail.default' => 'array']);
        }
    });

    it('does not report a console email test as sent through the log mailer outside development', function () {
        $admin = integrationsAdmin();
        app()->detectEnvironment(fn () => 'production');
        try {
            config(['mail.default' => 'log']);

            expect(fn () => app(ConsoleIntegrations::class)->sendTest($admin, 'mail'))
                ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toContain('MAIL_MAILER'));
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            config(['mail.default' => 'array']);
        }
        expect(PlatformAuditLog::query()->where('action', 'integrations.test_sent')->where('meta.result', 'sent')->count())->toBe(0);
    });

    it('still sends through the array mailer in tests', function () {
        Mail::raw('hello', fn ($m) => $m->to('someone@school.test'));

        expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(1);
    });

    it('asks for an email address, not a mobile number, when the account has none', function () {
        $admin = integrationsAdmin();
        $admin->forceFill(['email' => null]);

        expect(fn () => app(ConsoleIntegrations::class)->sendTest($admin, 'mail'))
            ->toThrow(fn (ApiException $e) => expect($e->getMessage())->toContain('email address')->not->toContain('mobile number'));
    });
});

it('live-checks MSG91 with the auth key in a header, never in the URL', function () {
    msg91Configured();
    Http::fake(['api.msg91.com/api/balance.json*' => Http::response('1520', 200)]);

    expect(Msg91SmsSender::probe()->result)->toBe('ok');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/balance.json')
        && $r->hasHeader('authkey', FAKE_MSG91_KEY)
        && ! str_contains($r->url(), FAKE_MSG91_KEY));
});
