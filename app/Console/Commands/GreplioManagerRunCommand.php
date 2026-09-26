<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\Manager\GreplioAutonomousManager;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Step 42 — the operational autonomous manager command.
 *
 * `--dry-run` decides what is due, explains every skip, and proves that no
 * domain write, AI call, provider call or notification happens.
 */
class GreplioManagerRunCommand extends Command
{
    protected $signature = 'greplio:manager-run
        {--tenant= : Tenant UUID}
        {--tenant-id= : Numeric tenant id alternative}
        {--dry-run : Determine due work only; no writes, no AI, no provider, no notifications}
        {--all-tenants : Process every eligible tenant (scheduled path)}
        {--limit= : Maximum tenants to process when using --all-tenants}
        {--now= : Fixed reference time (ISO-8601), used by simulations}';

    protected $description = 'Run the Step 42 autonomous manager cadence (monitor, prepare, ask, log)';

    public function handle(GreplioAutonomousManager $manager): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $trigger = $dryRun ? 'dry_run' : ($this->option('all-tenants') ? 'scheduled' : 'manual');
        $now = filled($this->option('now')) ? Carbon::parse((string) $this->option('now')) : null;

        if ((bool) $this->option('all-tenants')) {
            $this->runForAllTenants($manager, $dryRun, $trigger, $now);

            return self::SUCCESS;
        }

        $tenant = $this->resolveTenant();
        if (! $tenant instanceof Tenant) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $summary = $manager->run($tenant, $dryRun, $trigger, $now);
        $this->printSummary($summary, verbose: true);

        return self::SUCCESS;
    }

    private function runForAllTenants(GreplioAutonomousManager $manager, bool $dryRun, string $trigger, ?Carbon $now): void
    {
        $limit = filled($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;
        $processed = 0;
        $skipped = 0;
        $failed = 0;

        Tenant::query()
            ->orderBy('id')
            ->chunkById(50, function ($tenants) use ($manager, $dryRun, $trigger, $now, $limit, &$processed, &$skipped, &$failed): void {
                foreach ($tenants as $tenant) {
                    if ($limit !== null && $processed >= $limit) {
                        return;
                    }

                    if (! $tenant instanceof Tenant) {
                        continue;
                    }

                    try {
                        $summary = $manager->run($tenant, $dryRun, $trigger, $now);
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->warn(sprintf('tenant=%s failed (%s)', $tenant->uuid, $exception::class));

                        continue;
                    }

                    if (in_array(($summary['status'] ?? ''), ['INACTIVE_TENANT', 'OVERLAP_SKIPPED'], true)) {
                        $skipped++;

                        continue;
                    }

                    $processed++;
                    $this->line(sprintf(
                        'tenant=%s status=%s due=%d skipped=%d executed=%d work_items=%d ai=%d provider=%d needs_you=%d ready_for_you=%d',
                        $tenant->uuid,
                        (string) ($summary['status'] ?? ''),
                        (int) ($summary['components_due'] ?? 0),
                        (int) ($summary['components_skipped'] ?? 0),
                        (int) ($summary['components_executed'] ?? 0),
                        (int) ($summary['work_items_created'] ?? 0),
                        (int) ($summary['ai_calls'] ?? 0),
                        (int) ($summary['provider_calls'] ?? 0),
                        count($summary['needs_you'] ?? []),
                        count($summary['ready_for_you'] ?? []),
                    ));
                }
            });

        $this->line(sprintf('MANAGER tenants_processed=%d tenants_skipped=%d tenants_failed=%d', $processed, $skipped, $failed));
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function printSummary(array $summary, bool $verbose = false): void
    {
        $this->line(sprintf(
            'manager_run run=%s tenant=%s dry_run=%s status=%s locations=%d components=%d',
            (string) ($summary['run_id'] ?? 'n/a'),
            (string) ($summary['tenant_uuid'] ?? ''),
            ($summary['dry_run'] ?? false) ? 'yes' : 'no',
            (string) ($summary['status'] ?? ''),
            (int) ($summary['locations_considered'] ?? 0),
            count($summary['components'] ?? []),
        ));

        if (! $verbose) {
            return;
        }

        $rows = [];
        foreach (($summary['components'] ?? []) as $component) {
            $rows[] = [
                $component['component'],
                $component['owner'],
                (string) $component['status'],
                (string) ($component['due_reason'] ?? $component['skip_reason'] ?? ''),
                ($component['would_use_ai'] ?? false) ? 'yes' : 'no',
                ($component['would_use_provider'] ?? false) ? 'yes' : 'no',
                implode('; ', $component['would_prepare'] ?? []),
                (string) ($component['human_attention_state'] ?? ''),
            ];
        }

        $this->table(
            ['component', 'owner', 'status', 'reason', 'AI', 'provider', 'would prepare', 'attention'],
            $rows,
        );

        $this->line(sprintf(
            'counters due=%d executed=%d skipped=%d work_items=%d ai=%d provider=%d needs_you=%d ready_for_you=%d handled=%d',
            (int) ($summary['components_due'] ?? 0),
            (int) ($summary['components_executed'] ?? 0),
            (int) ($summary['components_skipped'] ?? 0),
            (int) ($summary['work_items_created'] ?? 0),
            (int) ($summary['ai_calls'] ?? 0),
            (int) ($summary['provider_calls'] ?? 0),
            count($summary['needs_you'] ?? []),
            count($summary['ready_for_you'] ?? []),
            (int) ($summary['handled_count'] ?? 0),
        ));
    }

    private function resolveTenant(): ?Tenant
    {
        if (filled($this->option('tenant-id'))) {
            return Tenant::query()->find((int) $this->option('tenant-id'));
        }

        if (filled($this->option('tenant'))) {
            return Tenant::query()->where('uuid', (string) $this->option('tenant'))->first();
        }

        return null;
    }
}
