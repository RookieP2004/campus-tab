<?php

namespace App\Modules\Integrations\Console;

use App\Modules\Audit\Domain\PlatformAuditRecorder;
use App\Support\Integrations\Integrations;
use Illuminate\Console\Command;

/**
 * Which outside services are ready: for each one the driver, whether its
 * .env keys are all set (naming the missing ones), missing packages, and
 * with --live a live check that sends nothing to anybody (MSG91 balance,
 * SMTP sign-in, SES quota, a bucket HEAD, Firebase sign-in, an APNs push to
 * a token that cannot exist, Razorpay reachability). Local drivers are
 * never called.
 *
 * Never prints a value from .env: only the names of the keys.
 *
 *   php artisan integrations:check
 *   php artisan integrations:check --live
 *   php artisan integrations:check --service=sms --live --json
 *
 * Exit code 1 when a service is misconfigured, missing keys or packages,
 * or (with --live) fails its live check.
 */
class IntegrationsCheckCommand extends Command
{
    protected $signature = 'integrations:check
        {--live : Also run each service\'s live check (sends nothing to real people)}
        {--service=* : Only these services (sms, mail, storage, push, payments)}
        {--json : Print JSON instead of a table}';

    protected $description = 'Report each outside service: driver, keys set or missing, and an optional live check';

    public function handle(Integrations $integrations, PlatformAuditRecorder $audit): int
    {
        $live = (bool) $this->option('live');
        /** @var list<string> $only */
        $only = (array) $this->option('service');
        $rows = array_values(array_filter($integrations->status($live), fn (array $r) => $only === [] || in_array($r['service'], $only, true)));

        if ($live) {
            $audit->record('integrations.live_checked', null, meta: ['services' => array_values(array_unique(array_column($rows, 'service'))), 'via' => 'command']);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['services' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(
                ['Service', 'Driver', 'State', 'Missing', 'Live check'],
                array_map(fn (array $r) => [
                    $r['label'],
                    $r['driver'] ?? '-',
                    self::stateText($r),
                    implode(', ', [...$r['missing'], ...array_map(fn (string $p) => 'package '.$p, $r['packages'])]) ?: '-',
                    $r['live'] === null ? ($live ? '-' : 'not run (--live)') : strtoupper((string) $r['live']['result']).': '.$r['live']['message'],
                ], $rows),
            );
            foreach ($rows as $r) {
                if ($r['note'] !== null) {
                    $this->line("  {$r['label']}: {$r['note']}");
                }
            }
        }

        $bad = array_filter($rows, fn (array $r) => in_array($r['state'], ['error', 'missing', 'package_missing'], true) || ($r['live']['result'] ?? null) === 'fail');

        return $bad === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array<string, mixed>  $r */
    private static function stateText(array $r): string
    {
        return match ($r['state']) {
            'ready' => 'configured',
            'local' => 'local only',
            'missing' => 'missing keys',
            'package_missing' => 'package missing',
            'unknown' => 'not checkable',
            default => 'error: '.$r['message'],
        };
    }
}
