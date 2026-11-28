<?php

namespace App\Modules\Ptm\Console;

use App\Modules\Licensing\Domain\Modules;
use App\Modules\Ptm\Domain\Ptm;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan ptm:remind — the hourly parent-teacher meeting reminders,
 * run inside each active school that has the module on. One school
 * failing never stops the others.
 */
class SendPtmRemindersCommand extends Command
{
    protected $signature = 'ptm:remind {--school= : only this school code}';

    protected $description = 'Remind parents and teachers of parent-teacher meeting bookings that start soon';

    public function handle(TenantContext $context): int
    {
        $query = Tenant::query()->where('status', Tenant::STATUS_ACTIVE);
        if (is_string($this->option('school'))) {
            $query->where('code', $this->option('school'));
        }

        foreach ($query->get() as $tenant) {
            try {
                $result = $context->run($tenant->id, fn () => app(Modules::class)->enabled('ptm') ? app(Ptm::class)->sendReminders($tenant) : null);
                $this->line($result === null ? "{$tenant->code}: module off" : "{$tenant->code}: {$result['parents']} parents, {$result['teachers']} teachers reminded");
            } catch (Throwable $e) {
                report($e);
                $this->error("{$tenant->code}: failed");
            }
        }

        return self::SUCCESS;
    }
}
