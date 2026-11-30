<?php

namespace App\Modules\People\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\People\Models\AdmissionCounter;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use MongoDB\Collection;
use MongoDB\Laravel\Connection;
use MongoDB\Operation\FindOneAndUpdate;

/**
 * Admission numbers. Every admission gets one automatically, in one fixed
 * pattern for every school (not a setting):
 *
 *   <short code>/<year>/<number>, e.g. SPS/2026/0413
 *
 *  - short code: the school code up to its first dash, letters and digits
 *    only (SPS-BPL-7K3 gives SPS, SUNRISE-BPL gives SUNRISE);
 *  - year: the starting year of the academic year the student joins (the
 *    admission goes into that year's section), so 2026-27 gives 2026;
 *  - number: four digits (more after 9999), restarting at 0001 each
 *    academic year.
 *
 * Nobody types it on the admission screen. The one exception is the Excel
 * import of existing students, which may keep each student's old number
 * (Importer checks it is unused, the recycle bin included).
 *
 * The running number is one counter document per school and year
 * (key admission:<year>), incremented with a single atomic findOneAndUpdate
 * ($inc, upsert), so two clerks never get the same number. Inside the
 * admission's transaction the increment rolls back with it, so a failed
 * admission loses no number; two at once conflict on the counter and the
 * transaction is retried. A number that is already taken (an imported old
 * number, also in the recycle bin, in any letter case) is skipped.
 */
class AdmissionNumbers
{
    public const DIGITS = 4;

    public function __construct(private readonly TenantContext $tenant) {}

    /** The school code up to the first dash, upper case, letters and digits only. */
    public static function shortCode(string $schoolCode): string
    {
        $first = explode('-', trim($schoolCode), 2)[0];

        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $first));
    }

    public static function yearToken(AcademicYear $year): string
    {
        return substr((string) $year->starts_on, 0, 4);
    }

    public static function render(string $shortCode, string $year, int $seq): string
    {
        return $shortCode.'/'.$year.'/'.str_pad((string) $seq, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The next free number for an admission into this academic year.
     * Inside a transaction the counter moves with it.
     */
    public function next(AcademicYear $year): string
    {
        $tenant = Tenant::query()->find($this->tenant->require());
        $shortCode = $tenant instanceof Tenant ? self::shortCode((string) $tenant->code) : '';

        if ($shortCode === '') {
            throw new LogicException('The school has no code to start its admission numbers with.');
        }

        $yearToken = self::yearToken($year);
        $key = 'admission:'.$yearToken;

        // Skips numbers already taken; bounded so it can never loop for ever.
        for ($tries = 0; $tries < 1000; $tries++) {
            $number = self::render($shortCode, $yearToken, $this->increment($key));

            // In any letter case: an import keeps an old number as typed
            // (sps/2026/0002), and the Importer treats numbers as one in any case.
            if (! Student::query()->withTrashed()->where('admission_no', 'regex', '/^'.preg_quote($number, '/').'$/i')->exists()) {
                return $number;
            }
        }

        throw new LogicException('No free admission number was found.');
    }

    private function increment(string $key): int
    {
        /** @var Connection $db */
        $db = DB::connection('mongodb');
        $session = $db->getSession();
        $tenantId = $this->tenant->require();
        $options = ['upsert' => true, 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER];
        if ($session !== null && $session->isInTransaction()) {
            $options['session'] = $session;
        }

        $doc = AdmissionCounter::raw(fn (Collection $c) => $c->findOneAndUpdate(
            ['tenant_id' => $tenantId, 'key' => $key],
            ['$inc' => ['value' => 1], '$setOnInsert' => ['tenant_id' => $tenantId, 'key' => $key]],
            $options,
        ));
        $value = $doc instanceof AdmissionCounter ? $doc->value : (is_array($doc) || is_object($doc) ? ((array) $doc)['value'] ?? null : null);
        if (! is_int($value) || $value < 1) {
            throw new LogicException('The admission counter did not return a number.');
        }

        return $value;
    }
}
