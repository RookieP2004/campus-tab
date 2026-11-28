<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/**
 * Scheduling, after the code review:
 *  - schedule_locks: one small document per school and key, written inside
 *    a transaction so concurrent check-then-write rules are serialised
 *    (Timetable\Domain\ScheduleLock).
 *  - timetables.draft_key: the section id while a version is a live draft
 *    (null once published or deleted). A unique index over it keeps one
 *    draft per section, also against a restore from the recycle bin or two
 *    requests at once. A draft made before this migration gets its key the
 *    next time it is saved.
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        Schema::create('schedule_locks', function (Blueprint $c): void {
            $c->index(['tenant_id', 'key'], 'tenant_key_unique', null, ['unique' => true]);
        });

        Schema::table('timetables', function (Blueprint $c): void {
            $c->index(['tenant_id', 'draft_key'], 'tenant_draft_key_unique', null, [
                'unique' => true, 'partialFilterExpression' => ['draft_key' => ['$type' => 'string']],
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('timetables', function (Blueprint $c): void {
            $c->dropIndex('tenant_draft_key_unique');
        });
        Schema::dropIfExists('schedule_locks');
    }
};
