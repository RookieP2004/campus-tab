<?php

namespace App\Modules\Timetable\Domain;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Query\Builder;

/**
 * A lock for check-then-write rules inside a MongoDB transaction.
 *
 * Snapshot isolation lets two transactions that only read each other's
 * records both commit (two sections published at once, each putting the
 * same teacher in Monday period 2). Taking the same lock writes the same
 * small document in both, so one of them hits a write conflict, runs
 * again, and its checks then see the other's records.
 *
 * Keys: "timetable" (publishing and saving timetables in a school) and
 * "teacher:<staff id>" (a teacher's arrangement periods and duties).
 * Documents live in schedule_locks, one per school and key.
 */
class ScheduleLock
{
    public function __construct(private readonly TenantContext $context) {}

    /** Call inside the transaction, before the checks. */
    public function take(string $key): void
    {
        /** @var Builder $query */
        $query = DB::connection('mongodb')->table('schedule_locks');
        $query->where('tenant_id', $this->context->require())->where('key', $key)->update(['$inc' => ['n' => 1]], ['upsert' => true]);
    }
}
