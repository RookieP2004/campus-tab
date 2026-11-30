<?php

namespace App\Modules\Platform\Domain;

use App\Modules\Licensing\Domain\LicenceKey;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Makes the code of a new school. Nobody types it: the console form shows
 * the code made here (with a "Regenerate" button) and `platform:create-school`
 * prints it.
 *
 *   "Sunrise Public School", "Bhopal"  ->  SPS-BPL-7K3
 *
 *  - Initials: the first letter (or digit) of each word of the name,
 *    leaving out The, A, An, Of, And, For, At, In; at most four. A name
 *    with one such word uses its first three characters instead
 *    ("Sunrise" SUN).
 *  - City part: the city's first letter, then its next consonants, skipping
 *    H, Y, vowels and a repeat of the letter just taken, three letters in
 *    all (Bhopal BPL, Indore IND, Jaipur JPR). A city with fewer consonants
 *    uses its first three letters instead (Delhi DEL, Pune PUN); a city
 *    shorter than three letters is padded with X. No city, no city part.
 *  - Random part: three characters from the licence-key alphabet
 *    (LicenceKey::ALPHABET, no 0, O, 1 or I), drawn again while the code is
 *    taken.
 *
 * Every code made here is remembered for ISSUED_HOURS (cache), and a
 * school is created only with a code made here (wasIssued), so a client
 * cannot pick its own random part.
 *
 * Every code passes the code rule in Tenancy\TenantProvisioner (3 to 30
 * characters, A-Z, 0-9 and single dashes); the longest is 12 characters.
 * Schools created before this rule keep their codes (SUNRISE-BPL).
 */
class SchoolCodeGenerator
{
    public const RANDOM_LENGTH = 3;

    private const INITIALS_MAX = 4;

    private const SINGLE_WORD_LENGTH = 3;

    private const CITY_PART_LENGTH = 3;

    private const ATTEMPTS = 50;

    /** Codes generate() made are remembered this long (cache), so a create accepts only those. */
    public const ISSUED_HOURS = 24;

    private const ISSUED_KEY = 'platform:school-code-issued:';

    /** Words left out of the initials. */
    private const SKIP_WORDS = ['THE', 'A', 'AN', 'OF', 'AND', 'FOR', 'AT', 'IN'];

    /** A free code for this name and city; null when the name has no letters or digits. */
    public function generate(string $name, ?string $city = null): ?string
    {
        $prefix = $this->prefix($name, $city);

        if ($prefix === null) {
            return null;
        }

        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $code = $prefix.'-'.$this->randomPart();

            if (Tenant::findByCode($code) === null) {
                Cache::put(self::ISSUED_KEY.$code, true, now()->addHours(self::ISSUED_HOURS));

                return $code;
            }
        }

        throw new ApiException('code_unavailable', 'No free school code could be made for this name and city. Try again.', 409);
    }

    /**
     * Whether the code has the shape this rule makes for this name and city
     * (the prefix exactly, then three alphabet characters). Being free is
     * checked separately when the school is created.
     */
    public function isGeneratedFor(string $code, string $name, ?string $city = null): bool
    {
        $prefix = $this->prefix($name, $city);

        return $prefix !== null
            && preg_match('/^'.preg_quote($prefix, '/').'-['.LicenceKey::ALPHABET.']{'.self::RANDOM_LENGTH.'}$/', Tenant::normaliseCode($code)) === 1;
    }

    /** Whether generate() made this code in the last ISSUED_HOURS hours and it has not been used yet. */
    public function wasIssued(string $code): bool
    {
        return Cache::has(self::ISSUED_KEY.Tenant::normaliseCode($code));
    }

    /** A code that made a school is not taken again. */
    public function forget(string $code): void
    {
        Cache::forget(self::ISSUED_KEY.Tenant::normaliseCode($code));
    }

    /** The code before the random part: initials, then the city part when there is a city. */
    public function prefix(string $name, ?string $city = null): ?string
    {
        $initials = $this->initials($name);

        if ($initials === null) {
            return null;
        }

        $cityPart = $city === null ? null : $this->cityPart($city);

        return $cityPart === null ? $initials : $initials.'-'.$cityPart;
    }

    public function initials(string $name): ?string
    {
        $words = self::words($name);

        if ($words === []) {
            return null;
        }

        $significant = array_values(array_filter($words, fn (string $w) => ! in_array($w, self::SKIP_WORDS, true)));
        $significant = $significant === [] ? $words : $significant;

        if (count($significant) === 1) {
            return substr($significant[0], 0, self::SINGLE_WORD_LENGTH);
        }

        return substr(implode('', array_map(fn (string $w) => $w[0], $significant)), 0, self::INITIALS_MAX);
    }

    public function cityPart(string $city): ?string
    {
        $letters = preg_replace('/[^A-Z]/', '', Str::upper(Str::ascii($city))) ?? '';

        if ($letters === '') {
            return null;
        }

        $picked = $letters[0];

        for ($i = 1, $n = strlen($letters); $i < $n && strlen($picked) < self::CITY_PART_LENGTH; $i++) {
            $letter = $letters[$i];

            if (str_contains('AEIOUHY', $letter) || $letter === $picked[strlen($picked) - 1]) {
                continue;
            }

            $picked .= $letter;
        }

        if (strlen($picked) < self::CITY_PART_LENGTH) {
            $picked = substr($letters, 0, self::CITY_PART_LENGTH);
        }

        return str_pad($picked, self::CITY_PART_LENGTH, 'X');
    }

    /** Three characters from the licence-key alphabet. */
    protected function randomPart(): string
    {
        $part = '';

        for ($i = 0; $i < self::RANDOM_LENGTH; $i++) {
            $part .= LicenceKey::ALPHABET[random_int(0, strlen(LicenceKey::ALPHABET) - 1)];
        }

        return $part;
    }

    /**
     * Upper-case ASCII words of letters and digits; apostrophes join
     * ("Xavier's" is XAVIERS), anything else splits.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $ascii = Str::upper(Str::ascii($text));
        $ascii = str_replace(["'", '`'], '', $ascii);

        return array_values(array_filter(preg_split('/[^A-Z0-9]+/', $ascii) ?: [], fn (string $w) => $w !== ''));
    }
}
