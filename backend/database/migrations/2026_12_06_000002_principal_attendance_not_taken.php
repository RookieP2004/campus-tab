<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Connection;

/**
 * Nobody takes the Principal's attendance (StaffAttendanceService::tracked):
 * the Principal's system role in every school loses its own check-in
 * (`staff_attendance.mark:own`), from the role and from the seeded baseline,
 * so `identity:sync-roles --with-new-permissions` does not bring it back.
 * The code refuses a Principal's check-in either way; this only takes the
 * "My attendance" screen away from them.
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    private const PERMISSION = 'staff_attendance.mark:own';

    public function up(): void
    {
        /** @var Connection $db */
        $db = DB::connection('mongodb');

        $db->getCollection('roles')->updateMany(
            ['name' => 'principal', 'is_system' => true],
            ['$pull' => ['permissions' => self::PERMISSION, 'seeded_permissions' => self::PERMISSION]],
        );
    }

    public function down(): void
    {
        /** @var Connection $db */
        $db = DB::connection('mongodb');

        $db->getCollection('roles')->updateMany(
            ['name' => 'principal', 'is_system' => true],
            ['$addToSet' => ['permissions' => self::PERMISSION, 'seeded_permissions' => self::PERMISSION]],
        );
    }
};
