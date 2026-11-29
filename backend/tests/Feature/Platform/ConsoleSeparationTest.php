<?php

use App\Modules\Audit\Models\PlatformAuditLog;
use App\Modules\Identity\Models\PlatformAdmin;
use App\Modules\Platform\Domain\PlatformAdmins;
use App\Modules\Platform\Mail\ConsolePasswordLinkMail;
use App\Modules\Platform\Mail\SecurityAlertMail;
use App\Modules\Platform\Models\PlatformAlert;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;
use Tests\Concerns\TestData;

uses(RefreshMongoDatabase::class, CreatesSchools::class);

/*
| Decision 0019: the platform console is its own app on its own address
| (CONSOLE_URL). Its API answers only the console's origin and, when
| PLATFORM_ALLOWED_IPS is set, only those addresses. School and platform
| credentials never open each other's routes.
*/

const SEP_SCHOOL_ORIGIN = 'http://127.0.0.1:5173';
const SEP_CONSOLE_ORIGIN = 'http://127.0.0.1:5174';

function sepAdmin(): PlatformAdmin
{
    $admin = PlatformAdmin::create(['name' => 'Ravi Platform', 'email' => 'ravi@campustab.test', 'password' => TestData::PASSWORD]);
    $admin->forceFill(['mfa' => ['enabled' => true], 'mfa_secret' => app(Google2FA::class)->generateSecretKey(32)])->save();

    return $admin;
}

function sepPreflight(object $test, string $path, string $origin): object
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
    ]);
}

describe('links', function () {
    it('points the set-password link at the console address', function () {
        Mail::fake();
        $admin = PlatformAdmin::create(['name' => 'Meera Platform', 'email' => 'meera@campustab.test']);

        $url = app(PlatformAdmins::class)->sendLink($admin);

        expect($url)->toStartWith('http://127.0.0.1:5174/set-password?token=')->not->toContain('5173')->not->toContain('/console/');
        Mail::assertSent(ConsolePasswordLinkMail::class);
    });

    it('points the security alert email at the console address', function () {
        $alert = (new PlatformAlert)->forceFill(['school_code' => 'NEW-BPL', 'message' => 'NEW-BPL: 26 failed sign ins in the last hour.']);

        $html = (string) (new SecurityAlertMail($alert))->content()->htmlString;

        expect($html)->toContain('http://127.0.0.1:5174/schools/NEW-BPL')->not->toContain('5173');
    });

    it('takes the address from CONSOLE_URL', function () {
        config(['identity.console_url' => 'https://console.campustab.test']);
        Mail::fake();
        $admin = PlatformAdmin::create(['name' => 'Meera Platform', 'email' => 'meera@campustab.test']);

        expect(app(PlatformAdmins::class)->sendLink($admin))->toStartWith('https://console.campustab.test/set-password?token=');
    });
});

describe('CORS', function () {
    it('lets only the console origin call the platform API, with credentials', function () {
        sepPreflight($this, '/api/v1/platform/auth/login', SEP_CONSOLE_ORIGIN)
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', SEP_CONSOLE_ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        foreach ([SEP_SCHOOL_ORIGIN, 'capacitor://localhost', 'https://localhost', 'https://evil.example'] as $origin) {
            sepPreflight($this, '/api/v1/platform/auth/login', $origin)->assertHeaderMissing('Access-Control-Allow-Origin');
        }

        // A real request from the school origin gets no CORS headers either.
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->withHeaders(['Origin' => SEP_SCHOOL_ORIGIN])->getJson('/api/v1/platform/me')
            ->assertUnauthorized()->assertHeaderMissing('Access-Control-Allow-Origin');
    });

    it('never lets the console origin call the school API', function () {
        // Laravel's CORS names its one allowed origin (the school app) whoever
        // asks; never the console's, so a browser refuses the call.
        $allowOrigin = sepPreflight($this, '/api/v1/auth/login', SEP_CONSOLE_ORIGIN)->headers->get('Access-Control-Allow-Origin');
        expect($allowOrigin)->not->toBe(SEP_CONSOLE_ORIGIN)->and($allowOrigin)->not->toBe('*');

        sepPreflight($this, '/api/v1/auth/login', SEP_SCHOOL_ORIGIN)
            ->assertHeader('Access-Control-Allow-Origin', SEP_SCHOOL_ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        // The apps keep their bearer-token CORS on the school API.
        sepPreflight($this, '/api/v1/auth/login', 'capacitor://localhost')
            ->assertHeader('Access-Control-Allow-Origin', 'capacitor://localhost')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    });
});

describe('allowed IP addresses', function () {
    it('allows every address while PLATFORM_ALLOWED_IPS is empty', function () {
        config(['identity.platform.allowed_ips' => []]);

        $this->getJson('/api/v1/platform/me')->assertForbidden()->assertJsonPath('error.code', 'console_browser_only');
    });

    it('answers any other address with the same 404 as a missing route, and audits it', function () {
        config(['identity.platform.allowed_ips' => ['203.0.113.7', '198.51.100.0/24']]);
        $headers = fn ($response) => collect($response->headers->all())->except(['date', 'set-cookie'])->sortKeys()->all();

        // From an allowed address: a platform route that does not exist.
        $missing = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/v1/platform/no-such-route')->assertNotFound();

        // From anywhere else: real platform routes answer exactly the same.
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $refused = $this->getJson('/api/v1/platform/no-such-route')->assertNotFound()->assertExactJson($missing->json());
        expect($headers($refused))->toBe($headers($missing));
        $this->postJson('/api/v1/platform/auth/login', ['email' => 'ravi@campustab.test', 'password' => TestData::PASSWORD])
            ->assertNotFound()->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'The route api/v1/platform/auth/login could not be found.', 'details' => []]]);
        $this->getJson('/api/v1/platform/schools')->assertNotFound()->assertJsonPath('error.message', 'The route api/v1/platform/schools could not be found.');

        $refused = PlatformAuditLog::query()->where('action', 'console.ip_refused')->get();
        // At most one entry a minute per address, so a scan cannot flood the log.
        expect($refused)->toHaveCount(1)
            ->and($refused->first()->ip)->toBe('127.0.0.1')
            ->and($refused->first()->meta['path'])->toBe('/api/v1/platform/no-such-route');

        // The school API is not affected.
        $this->getJson('/api/v1/me')->assertUnauthorized();
    });

    it('lets an allowed address or range through', function () {
        config(['identity.platform.allowed_ips' => ['203.0.113.7', '198.51.100.0/24']]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/v1/platform/me')->assertForbidden()->assertJsonPath('error.code', 'console_browser_only');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])->getJson('/api/v1/platform/me')->assertForbidden()->assertJsonPath('error.code', 'console_browser_only');
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.101.1'])->getJson('/api/v1/platform/me')->assertNotFound();

        expect(PlatformAuditLog::query()->where('action', 'console.ip_refused')->count())->toBe(1);
    });
});

describe('school and platform credentials stay apart', function () {
    it('never opens a platform route with a school token', function () {
        $school = $this->activeSchool('APART-BPL');
        $token = $this->tokenFor($school['chief']);

        foreach (['/api/v1/platform/me', '/api/v1/platform/schools', '/api/v1/platform/audit-logs'] as $path) {
            app('auth')->forgetGuards();
            $this->flushHeaders();
            $this->withToken($token)->getJson($path)->assertForbidden()->assertJsonPath('error.code', 'console_browser_only');

            // Not even from the console's own origin, where a session exists.
            app('auth')->forgetGuards();
            $this->flushHeaders();
            $this->withHeaders(['Origin' => SEP_CONSOLE_ORIGIN, 'Referer' => SEP_CONSOLE_ORIGIN.'/'])->withToken($token)->getJson($path)->assertUnauthorized();
        }

        // Nor the support-session route, which takes platform tokens only.
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->withToken($token)->postJson('/api/v1/platform/support/sessions', ['school_code' => 'APART-BPL'])->assertUnauthorized();
    });

    it('never opens a platform route with a school browser session', function () {
        $school = $this->activeSchool('APART-BPL');
        $browser = fn () => tap($this, function () {
            app('auth')->forgetGuards();
            $this->flushHeaders();
        })->withHeaders(['Origin' => SEP_SCHOOL_ORIGIN, 'Referer' => SEP_SCHOOL_ORIGIN.'/'])->withCredentials()->withCookie((string) config('session.cookie'), session()->getId());

        $challenge = $browser()->postJson('/api/v1/auth/login', ['school_code' => 'APART-BPL', 'login' => $school['chief']->email, 'password' => TestData::PASSWORD])
            ->assertOk()->json('data.challenge');
        $browser()->postJson('/api/v1/auth/mfa/verify', ['challenge' => $challenge, 'code' => $this->totp($school['chief'])])->assertOk();
        $browser()->getJson('/api/v1/me')->assertOk();

        $browser()->getJson('/api/v1/platform/me')->assertUnauthorized();
        $browser()->getJson('/api/v1/platform/schools')->assertUnauthorized();
    });

    it('never opens a school route with a platform token that is not a support session', function () {
        $this->activeSchool('APART-BPL');
        $admin = sepAdmin();

        foreach ([['platform'], ['*']] as $abilities) {
            app('auth')->forgetGuards();
            $this->flushHeaders();
            $this->withToken($admin->createToken('x', $abilities)->plainTextToken)->getJson('/api/v1/users')
                ->assertForbidden()->assertJsonPath('error.code', 'school_account_required');
        }
    });

    it('never opens a school route with a console session', function () {
        $this->activeSchool('APART-BPL');
        $admin = sepAdmin();
        $browser = fn () => tap($this, function () {
            app('auth')->forgetGuards();
            $this->flushHeaders();
        })->withHeaders(['Origin' => SEP_CONSOLE_ORIGIN, 'Referer' => SEP_CONSOLE_ORIGIN.'/'])->withCredentials()->withCookie((string) config('session.cookie'), session()->getId());

        $challenge = $browser()->postJson('/api/v1/platform/auth/login', ['email' => $admin->email, 'password' => TestData::PASSWORD])->assertOk()->json('data.challenge');
        $code = app(Google2FA::class)->getCurrentOtp((string) PlatformAdmin::query()->findOrFail($admin->getKey())->mfa_secret);
        $browser()->postJson('/api/v1/platform/auth/mfa/verify', ['challenge' => $challenge, 'code' => $code])->assertOk();
        $browser()->getJson('/api/v1/platform/me')->assertOk();

        foreach (['/api/v1/me', '/api/v1/users', '/api/v1/students'] as $path) {
            $browser()->getJson($path)->assertUnauthorized();
        }
    });
});
