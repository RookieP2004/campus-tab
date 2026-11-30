<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Connection;

/**
 * The look is fixed (v1.7, CONVENTIONS rule 3.10): there is no theme
 * preference any more, so the stored one leaves every account. Nothing reads
 * it; this only stops a value nobody can see or change being kept (and
 * exported in a person's data). Not reversible: the old value is not needed.
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        /** @var Connection $db */
        $db = DB::connection('mongodb');

        foreach (['users', 'platform_admins'] as $collection) {
            $db->getCollection($collection)->updateMany(
                ['theme' => ['$exists' => true]],
                ['$unset' => ['theme' => '']],
            );
        }
    }

    public function down(): void
    {
        // Nothing to restore.
    }
};
