<?php

use App\Modules\Audit\Models\PlatformAuditLog;
use App\Modules\Identity\Models\PlatformAdmin;
use App\Modules\Licensing\Domain\LicenceKey;
use App\Modules\Platform\Domain\SchoolCodeGenerator;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\Artisan;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;
use Tests\Concerns\TestData;

uses(RefreshMongoDatabase::class, CreatesSchools::class);

/*
| The school code is made by the console, never typed: initials of the name,
| a three-letter city part and three random characters from the licence-key
| alphabet (SPS-BPL-7K3), unique on the server. The form sends back the code
| it showed; anything else is refused. The code never changes once the
| school is active.
*/

function codeRandom(): string
{
    return '['.LicenceKey::ALPHABET.']{3}';
}

function codeBrowser(object $test): object
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withHeaders(['Origin' => 'http://127.0.0.1:5174', 'Referer' => 'http://127.0.0.1:5174/'])
        ->withCredentials()->withCookie((string) config('session.cookie'), session()->getId());
}

function codeConsoleSignIn(object $test): void
{
    $admin = PlatformAdmin::create(['name' => 'Ravi Platform', 'email' => 'ravi@campustab.test', 'password' => TestData::PASSWORD]);
    $admin->forceFill(['mfa' => ['enabled' => true], 'mfa_secret' => app(Google2FA::class)->generateSecretKey(32)])->save();

    $challenge = codeBrowser($test)->postJson('/api/v1/platform/auth/login', ['email' => 'ravi@campustab.test', 'password' => TestData::PASSWORD])->json('data.challenge');
    $secret = PlatformAdmin::query()->find($admin->getKey())->mfa_secret;
    codeBrowser($test)->postJson('/api/v1/platform/auth/mfa/verify', ['challenge' => $challenge, 'code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();
}

/** A generator whose random parts come from the list, in turn (the last one repeats). */
function scriptedCodes(array $parts): void
{
    app()->instance(SchoolCodeGenerator::class, new class($parts) extends SchoolCodeGenerator
    {
        /** @param list<string> $parts */
        public function __construct(private array $parts) {}

        protected function randomPart(): string
        {
            return count($this->parts) > 1 ? array_shift($this->parts) : $this->parts[0];
        }
    });
}

function schoolBody(array $overrides = []): array
{
    return array_merge(['name' => 'Sunrise Public School', 'city' => 'Bhopal', 'email' => 'office@sunrise-new.test'], $overrides);
}

describe('the rule', function () {
    it('makes the part before the random characters from the name and city', function (string $name, ?string $city, string $prefix) {
        expect(app(SchoolCodeGenerator::class)->prefix($name, $city))->toBe($prefix);
    })->with([
        ['Sunrise Public School', 'Bhopal', 'SPS-BPL'],
        ['The Green Valley School', 'Indore', 'GVS-IND'],
        ['Shri Ram Vidya Mandir', 'Jaipur', 'SRVM-JPR'],
        ["St. Xavier's High School", 'Delhi', 'SXHS-DEL'],
        ['School of Arts and Science', 'Pune', 'SAS-PUN'],
        ['Delhi Public School Vasant Kunj Branch', 'Mumbai', 'DPSV-MUM'],
        ['Sunrise Public School', null, 'SPS'],
        ['Sunrise Public School', '  ', 'SPS'],
        ['Sunrise Public School', 'Ka', 'SPS-KAX'],
        ['DAV 2 School', 'Ujjain', 'D2S-UJN'],
        ['Kendriya', 'Bhopal', 'KEN-BPL'],
        ['The', null, 'THE'],
        ['Ünïcödé Schüle', 'Zürich', 'US-ZRC'],
    ]);

    it('ends in three characters from the licence-key alphabet', function () {
        $code = app(SchoolCodeGenerator::class)->generate('Sunrise Public School', 'Bhopal');

        expect($code)->toMatch('/^SPS-BPL-'.codeRandom().'$/')
            ->and(substr((string) $code, -3))->not->toMatch('/[01OI]/');
    });

    it('gives nothing for a name with no letters or digits', function () {
        expect(app(SchoolCodeGenerator::class)->generate('— !! —', 'Bhopal'))->toBeNull();
    });

    it('always passes the code rule', function (string $name, ?string $city) {
        $code = app(SchoolCodeGenerator::class)->generate($name, $city);

        expect($code)->toMatch('/^[A-Z0-9]+(-[A-Z0-9]+)*$/')
            ->and(strlen($code))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(30);
    })->with([
        ['Sunrise Public School', 'Bhopal'],
        ['X', null],
        ['a-b-c', 'h'],
        [str_repeat('Long ', 40), str_repeat('City', 20)],
        ['100 Years School', '42'],
    ]);

    it('draws the random part again while the code is taken', function () {
        $this->pendingSchool('SPS-BPL-AAA');
        $this->pendingSchool('SPS-BPL-BBB');
        scriptedCodes(['AAA', 'BBB', 'C7K']);

        expect(app(SchoolCodeGenerator::class)->generate('Sunrise Public School', 'Bhopal'))->toBe('SPS-BPL-C7K');
    });

    it('gives up with a clear error when every try is taken', function () {
        $this->pendingSchool('SPS-BPL-AAA');
        scriptedCodes(['AAA']);

        expect(fn () => app(SchoolCodeGenerator::class)->generate('Sunrise Public School', 'Bhopal'))
            ->toThrow(ApiException::class);
    });

    it('knows a code it made for this name and city from anything else', function () {
        $codes = app(SchoolCodeGenerator::class);

        expect($codes->isGeneratedFor('SPS-BPL-7K3', 'Sunrise Public School', 'Bhopal'))->toBeTrue()
            ->and($codes->isGeneratedFor('sps-bpl-7k3', 'Sunrise Public School', 'Bhopal'))->toBeTrue()
            ->and($codes->isGeneratedFor('SPS-7K3', 'Sunrise Public School', null))->toBeTrue()
            ->and($codes->isGeneratedFor('SUNRISE-BPL', 'Sunrise Public School', 'Bhopal'))->toBeFalse()
            ->and($codes->isGeneratedFor('SPS-BPL-7K0', 'Sunrise Public School', 'Bhopal'))->toBeFalse()
            ->and($codes->isGeneratedFor('SPS-BPL-7K3X', 'Sunrise Public School', 'Bhopal'))->toBeFalse()
            ->and($codes->isGeneratedFor('SPS-IND-7K3', 'Sunrise Public School', 'Bhopal'))->toBeFalse()
            ->and($codes->isGeneratedFor('GVS-BPL-7K3', 'Sunrise Public School', 'Bhopal'))->toBeFalse();
    });
});

describe('the console', function () {
    it('needs a signed-in console admin', function () {
        codeBrowser($this)->getJson('/api/v1/platform/schools/code-suggestion?name=Sunrise')->assertUnauthorized();
    });

    it('makes a free code and creates the school with the code it showed', function () {
        codeConsoleSignIn($this);
        $this->pendingSchool('SPS-BPL-AAA');
        scriptedCodes(['AAA', 'K7M']);

        codeBrowser($this)->getJson('/api/v1/platform/schools/code-suggestion?'.http_build_query(['name' => 'Sunrise Public School', 'city' => 'Bhopal']))
            ->assertOk()->assertExactJson(['data' => ['code' => 'SPS-BPL-K7M']]);

        codeBrowser($this)->getJson('/api/v1/platform/schools/code-suggestion')->assertUnprocessable();

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody(['code' => 'SPS-BPL-K7M']))
            ->assertCreated()->assertJsonPath('data.code', 'SPS-BPL-K7M')->assertJsonPath('data.city', 'Bhopal');

        $entry = PlatformAuditLog::query()->where('action', 'school.created')->orderBy('at', 'desc')->firstOrFail();
        expect($entry->after['code'])->toBe('SPS-BPL-K7M')->and($entry->after['city'])->toBe('Bhopal');
    });

    it('makes the code itself when none is sent', function () {
        codeConsoleSignIn($this);

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody())
            ->assertCreated()->assertJsonPath('data.code', fn (string $code) => preg_match('/^SPS-BPL-'.codeRandom().'$/', $code) === 1);
    });

    it('refuses a code anybody typed', function (string $typed) {
        codeConsoleSignIn($this);

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody(['code' => $typed]))
            ->assertUnprocessable()->assertJsonPath('error.details.code.0', 'This code was not made for this school name and city. Make a new one.');

        expect(Tenant::query()->count())->toBe(0);
    })->with([
        'a code of their own' => ['SUNRISE-BHO'],
        'another school name' => ['GVS-BPL-7K3'],
        'another city' => ['SPS-IND-7K3'],
        'characters outside the alphabet' => ['SPS-BPL-OI0'],
        'a longer random part' => ['SPS-BPL-7K3M'],
    ]);

    it('refuses a shown code that has been taken meanwhile', function () {
        codeConsoleSignIn($this);
        scriptedCodes(['K7M']);
        codeBrowser($this)->getJson('/api/v1/platform/schools/code-suggestion?'.http_build_query(['name' => 'Sunrise Public School', 'city' => 'Bhopal']))
            ->assertOk()->assertJsonPath('data.code', 'SPS-BPL-K7M');
        $this->pendingSchool('SPS-BPL-K7M');

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody(['code' => 'SPS-BPL-K7M']))
            ->assertUnprocessable()->assertJsonPath('error.details.code.0', 'This school code is already taken.');
    });
});

describe('the command', function () {
    it('makes the code, prints it and takes no code of its own', function () {
        expect(Artisan::call('platform:create-school', ['name' => 'Sunrise Public School', '--city' => 'Bhopal', '--email' => 'office@sunrise.test']))->toBe(0);

        $tenant = Tenant::query()->where('name', 'Sunrise Public School')->firstOrFail();
        expect($tenant->code)->toMatch('/^SPS-BPL-'.codeRandom().'$/')
            ->and($tenant->city)->toBe('Bhopal')
            ->and(Artisan::output())->toContain('School code: '.$tenant->code);

        expect(fn () => Artisan::call('platform:create-school', ['code' => 'OWN-CODE', 'name' => 'Sunrise Public School', '--email' => 'office@own.test']))
            ->toThrow(InvalidArgumentException::class);
        expect(Tenant::findByCode('OWN-CODE'))->toBeNull();
    });
});

describe('once active', function () {
    it('keeps the code through every console path that changes a school', function () {
        codeConsoleSignIn($this);
        $this->activeSchool('SUNRISE-BPL');

        codeBrowser($this)->putJson('/api/v1/platform/schools/SUNRISE-BPL/client', ['code' => 'HACK-BPL', 'contact_person' => 'Asha Verma'])->assertOk();
        codeBrowser($this)->patchJson('/api/v1/platform/schools/SUNRISE-BPL/licence', ['code' => 'HACK-BPL', 'students' => 700])->assertOk();
        codeBrowser($this)->postJson('/api/v1/platform/schools/SUNRISE-BPL/licence/renew', ['code' => 'HACK-BPL', 'valid_to' => now()->addYears(3)->toDateString()])->assertOk();

        expect(Tenant::findByCode('HACK-BPL'))->toBeNull()
            ->and(Tenant::findByCode('SUNRISE-BPL'))->not->toBeNull();
    });

    it('refuses a code change on the model itself', function () {
        $tenant = $this->activeSchool('SUNRISE-BPL')['tenant']->fresh();

        expect(fn () => $tenant->update(['code' => 'OTHER-BPL']))->toThrow(LogicException::class, 'The code of an activated school cannot be changed.');
        expect(Tenant::findByCode('SUNRISE-BPL'))->not->toBeNull();

        // Other fields still save.
        $tenant->refresh()->update(['name' => 'Sunrise Public School']);
        expect(Tenant::findByCode('SUNRISE-BPL')->name)->toBe('Sunrise Public School');
    });
});

describe('only a code the console made', function () {
    it('refuses a code of the right shape that the console never showed', function () {
        codeConsoleSignIn($this);

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody(['code' => 'SPS-BPL-ZZZ']))
            ->assertUnprocessable()->assertJsonPath('error.details.code.0', 'This code was not made for this school name and city. Make a new one.');

        expect(Tenant::query()->count())->toBe(0);
    });

    it('takes a shown code once only', function () {
        codeConsoleSignIn($this);
        scriptedCodes(['K7M']);
        codeBrowser($this)->getJson('/api/v1/platform/schools/code-suggestion?'.http_build_query(['name' => 'Sunrise Public School', 'city' => 'Bhopal']))->assertOk();

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody(['code' => 'sps-bpl-k7m']))->assertCreated();
        expect(app(SchoolCodeGenerator::class)->wasIssued('SPS-BPL-K7M'))->toBeFalse();
    });

    it('answers a create that loses the race for its code with a 422, not a server error', function () {
        codeConsoleSignIn($this);
        scriptedCodes(['K7M']);
        codeBrowser($this)->getJson('/api/v1/platform/schools/code-suggestion?'.http_build_query(['name' => 'Sunrise Public School', 'city' => 'Bhopal']))
            ->assertOk()->assertJsonPath('data.code', 'SPS-BPL-K7M');

        // Another create takes the same code between the check and the insert.
        Tenant::creating(function (Tenant $tenant): void {
            if ($tenant->code === 'SPS-BPL-K7M' && Tenant::query()->count() === 0) {
                Tenant::query()->getConnection()->getCollection('tenants')->insertOne(['code' => 'SPS-BPL-K7M', 'name' => 'The Other Create']);
            }
        });

        codeBrowser($this)->postJson('/api/v1/platform/schools', schoolBody(['code' => 'SPS-BPL-K7M']))
            ->assertUnprocessable()->assertJsonPath('error.details.code.0', 'This school code is already taken.');
    });
});
