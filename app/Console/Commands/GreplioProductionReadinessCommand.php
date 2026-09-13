<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\GreplioDailyMonitoringService;
use App\Services\Greplio\Operations\GreplioProductionReadinessService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 24A — read-only production-pilot readiness.
 *
 * This is an operational audit command, not a monitoring product: no AI, no
 * provider calls by default, no writes. `--refresh` opts in to one bounded,
 * tenant-scoped canonical provider read cycle through the existing daily
 * monitoring dispatcher.
 */
#[Signature('greplio:production-readiness
    {--tenant= : Restrict to one tenant id or uuid}
    {--json : Emit machine-readable JSON}
    {--refresh : Dispatch one bounded canonical provider read cycle for the tenant (requires --tenant)}')]
#[Description('Read-only factory certificate for a real customer production pilot (connection, jobs, reads, safety, reports, isolation).')]
class GreplioProductionReadinessCommand extends Command
{
    public function handle(
        GreplioProductionReadinessService $readiness,
        GreplioDailyMonitoringService $dailyMonitoring,
    ): int {
        $tenantReference = $this->option('tenant');
        $refresh = (bool) $this->option('refresh');

        if ($refresh && blank($tenantReference)) {
            $this->error('--refresh requires --tenant so the read cycle stays bounded.');

            return self::FAILURE;
        }

        $tenants = $this->tenants($readiness, $tenantReference);

        if ($tenants === []) {
            $this->error('No tenant matched --tenant='.$tenantReference);

            return self::FAILURE;
        }

        $refreshResult = null;

        if ($refresh) {
            $refreshResult = $dailyMonitoring->dispatchDailyMonitoring(0, (int) $tenants[0]->id);
        }

        $reports = array_map(
            fn (Tenant $tenant): array => $readiness->evaluate($tenant),
            $tenants,
        );

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'generated_at' => now()->toIso8601String(),
                'refresh' => $refreshResult,
                'tenants' => $reports,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->exitCode($reports);
        }

        if ($refreshResult !== null) {
            $this->info(sprintf(
                'Canonical read cycle dispatched: %d review job(s), %d profile job(s) for %d eligible location(s).',
                $refreshResult['review_jobs_dispatched'],
                $refreshResult['profile_jobs_dispatched'],
                $refreshResult['eligible_locations'],
            ));
        }

        foreach ($reports as $report) {
            $this->newLine();
            $this->line(sprintf(
                'Tenant %d (%s) — %s — PILOT_READY: %s',
                $report['tenant']['id'],
                (string) $report['tenant']['name'],
                (string) $report['tenant']['uuid'],
                $report['pilot_ready'] ? 'YES' : 'NO',
            ));

            $this->table(
                ['Dimension', 'Status', 'Detail'],
                collect($report['dimensions'])
                    ->map(fn (array $dimension, string $name): array => [$name, $dimension['status'], $dimension['detail']])
                    ->values()
                    ->all(),
            );

            if ($report['blockers'] !== []) {
                $this->line('Blockers:');
                foreach ($report['blockers'] as $blocker) {
                    $this->line(' - '.$blocker);
                }
            }
        }

        return $this->exitCode($reports);
    }

    /**
     * @return array<int, Tenant>
     */
    private function tenants(GreplioProductionReadinessService $readiness, ?string $reference): array
    {
        if (filled($reference)) {
            $tenant = $readiness->findTenant((string) $reference);

            return $tenant === null ? [] : [$tenant];
        }

        return $readiness->pilotTenants();
    }

    /**
     * @param  array<int, array<string, mixed>>  $reports
     */
    private function exitCode(array $reports): int
    {
        foreach ($reports as $report) {
            if (($report['pilot_ready'] ?? false) !== true) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
