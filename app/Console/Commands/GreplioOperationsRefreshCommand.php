<?php

namespace App\Console\Commands;

use App\Models\BusinessIssue;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use App\Services\Greplio\Operations\GreplioTaskReminderService;
use App\Services\Greplio\Operations\HqOperationsInitiativeService;
use Illuminate\Console\Command;

/**
 * Step 11A — deterministic operations loop.
 *
 * Refreshes issue evidence/outcomes (BusinessIssueManagerService stays the
 * authority), prepares theme-specific actions, detects cross-location
 * initiatives, and processes bounded reminders/escalation. No provider
 * calls; no review API calls; no external sends beyond existing
 * notification channels.
 */
class GreplioOperationsRefreshCommand extends Command
{
    protected $signature = 'greplio:operations:refresh
        {--tenant= : Tenant UUID (required unless --all-tenants)}
        {--tenant-id= : Numeric tenant id alternative}
        {--location-id= : Single location id (optional)}
        {--dry-run : Print preflight without writing}
        {--all-tenants : Process every tenant (gated scheduler path)}';

    protected $description = 'Refresh operational issues, actions, initiatives, reminders, and outcomes (Step 11A)';

    public function handle(
        BusinessIssueManagerService $issues,
        GreplioOperationsActionService $operations,
        HqOperationsInitiativeService $initiatives,
        GreplioTaskReminderService $reminders,
    ): int {
        $dryRun = (bool) $this->option('dry-run');

        if ((bool) $this->option('all-tenants')) {
            foreach (Tenant::query()->orderBy('id')->get() as $tenantRow) {
                $this->runForTenant($tenantRow, $issues, $operations, $initiatives, $reminders, $dryRun);
            }

            return self::SUCCESS;
        }

        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $this->runForTenant($tenant, $issues, $operations, $initiatives, $reminders, $dryRun);

        return self::SUCCESS;
    }

    private function runForTenant(
        Tenant $tenant,
        BusinessIssueManagerService $issues,
        GreplioOperationsActionService $operations,
        HqOperationsInitiativeService $initiatives,
        GreplioTaskReminderService $reminders,
        bool $dryRun,
    ): void {
        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when(filled($this->option('location-id')), fn ($query) => $query->where('id', (int) $this->option('location-id')))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if (! $dryRun) {
            $result = $issues->refresh($tenant, $locationIds);
            $this->line(sprintf(
                'ISSUES: created=%d updated=%d actions_prepared=%d outcomes_updated=%d',
                $result['issues_created'],
                $result['issues_updated'],
                $result['actions_prepared'],
                $result['outcomes_updated'],
            ));
            $initiatives->refresh($tenant, $locationIds);
            $reminderStats = $reminders->process();
            $this->line(sprintf(
                'REMINDERS: due_soon=%d due_today=%d overdue=%d escalated=%d',
                $reminderStats['due_soon'],
                $reminderStats['due_today'],
                $reminderStats['overdue'],
                $reminderStats['escalated'],
            ));
        } else {
            $activeIssues = BusinessIssue::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->count();
            $this->line(sprintf('DRY_RUN: active_issues=%d locations=%d', $activeIssues, count($locationIds)));
        }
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
