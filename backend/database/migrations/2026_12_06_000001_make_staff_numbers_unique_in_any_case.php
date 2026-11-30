<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MongoDB\Collection;
use MongoDB\Laravel\Connection;

/**
 * Staff sign in with their staff number in any letter case, so the number
 * is unique in the school in any letter case: tenant_employee_code_unique
 * becomes a case-insensitive index (collation strength 2), which also
 * stops two creates at once from making SPS-007 and sps-007.
 *
 * A school that already holds the same number in two letter cases keeps
 * the old (exact-case) index, and a warning names the numbers: rename one
 * of each pair, then run this migration again (migrate:refresh --path).
 * Until then sign-in finds such a number only when typed exactly as stored
 * (SchoolUserLocator).
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    private const INDEX = 'tenant_employee_code_unique';

    public function up(): void
    {
        $staff = $this->staff();

        $clashes = iterator_to_array($staff->aggregate([
            ['$group' => ['_id' => ['tenant_id' => '$tenant_id', 'code' => ['$toUpper' => '$employee_code']], 'n' => ['$sum' => 1]]],
            ['$match' => ['n' => ['$gt' => 1]]],
            ['$limit' => 50],
        ]), false);

        if ($clashes !== []) {
            Log::warning('Staff numbers differing only in letter case; the staff number index stays case-sensitive until they are renamed.', [
                'numbers' => array_map(fn ($c) => ['tenant_id' => $c['_id']['tenant_id'] ?? null, 'code' => $c['_id']['code'] ?? null], $clashes),
            ]);

            return;
        }

        $this->dropIfExists($staff);
        $staff->createIndex(['tenant_id' => 1, 'employee_code' => 1], [
            'name' => self::INDEX, 'unique' => true, 'collation' => ['locale' => 'en', 'strength' => 2],
        ]);
    }

    public function down(): void
    {
        $staff = $this->staff();
        $this->dropIfExists($staff);
        $staff->createIndex(['tenant_id' => 1, 'employee_code' => 1], ['name' => self::INDEX, 'unique' => true]);
    }

    private function staff(): Collection
    {
        /** @var Connection $db */
        $db = DB::connection('mongodb');

        return $db->getCollection('staff');
    }

    private function dropIfExists(Collection $staff): void
    {
        foreach ($staff->listIndexes() as $index) {
            if ($index->getName() === self::INDEX) {
                $staff->dropIndex(self::INDEX);
            }
        }
    }
};
