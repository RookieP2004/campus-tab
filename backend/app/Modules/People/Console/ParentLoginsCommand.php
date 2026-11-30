<?php

namespace App\Modules\People\Console;

use App\Modules\People\Domain\ParentLogins;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Gives every guardian with a phone a parent login, in schools that make
 * them automatically (sign_in.automatic_parent_logins, on when missing).
 * For schools from before v1.7, when the office switched each one on by
 * hand. Safe to run again: guardians with a login, or turned off by the
 * office, are left alone. Sends nothing.
 */
class ParentLoginsCommand extends Command
{
    protected $signature = 'people:parent-logins
        {code? : one school code; all schools when left out}';

    protected $description = 'Give guardians with a phone their parent login (schools with automatic parent logins)';

    public function handle(TenantContext $context): int
    {
        $code = $this->argument('code');
        $tenants = is_string($code) ? array_filter([Tenant::findByCode($code)]) : Tenant::query()->get()->all();

        if ($tenants === []) {
            $this->error('No school found.');

            return self::FAILURE;
        }

        foreach ($tenants as $tenant) {
            $made = $context->run($tenant->id, function (): ?int {
                $logins = app(ParentLogins::class);

                return $logins->automatic() ? $logins->backfill() : null;
            });

            $this->line($made === null
                ? "{$tenant->code}: automatic parent logins are switched off; nothing made."
                : "{$tenant->code}: {$made} parent login(s) made.");
        }

        return self::SUCCESS;
    }
}
