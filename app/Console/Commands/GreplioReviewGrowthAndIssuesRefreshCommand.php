<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\DataHub\CustomerDataSourceHealthService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;
use App\Services\Greplio\ReviewRequestAudienceService;
use Illuminate\Console\Command;

/**
 * Step 6A — deterministic Review Growth + Issue -> Action -> Outcome refresh.
 *
 * Requires explicit tenant scope. Runs issue detection/outcomes (0 AI) and
 * prepares AT MOST ONE review-growth campaign draft per eligible location
 * using the existing ReviewRequestCampaign workflow. Never sends anything.
 */
class GreplioReviewGrowthAndIssuesRefreshCommand extends Command
{
    protected $signature = 'greplio:review-growth-and-issues:refresh
        {--tenant= : Tenant UUID to scope to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--location-id= : Single location id (optional)}
        {--dry-run : Print preflight without creating campaigns/actions}
        {--min-eligible= : Minimum eligible recipients before auto-preparing a campaign}
        {--all-tenants : Process every tenant (used by the gated scheduler)}
        {--limit=5 : Maximum locations to prepare this run}';

    protected $description = 'Refresh review growth signals, durable issues, actions, and outcomes (Step 6A)';

    public function handle(
        BusinessIssueManagerService $issues,
        ReviewGrowthManagerDecisionService $growth,
        ReviewGrowthCampaignPreparationService $campaigns,
    ): int {
        $tenant = $this->resolveTenant();
        if ((bool) $this->option('all-tenants') && $tenant === null) {
            foreach (Tenant::query()->orderBy('id')->get() as $tenantRow) {
                $this->runForTenant($tenantRow, $issues, $growth, $campaigns);
            }

            return self::SUCCESS;
        }

        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $this->runForTenant($tenant, $issues, $growth, $campaigns);

        return self::SUCCESS;
    }

    private function runForTenant(
        Tenant $tenant,
        BusinessIssueManagerService $issues,
        ReviewGrowthManagerDecisionService $growth,
        ReviewGrowthCampaignPreparationService $campaigns,
    ): void {
        $locationQuery = Location::query()->where('tenant_id', $tenant->id)->orderBy('id');
        if (filled($this->option('location-id'))) {
            $locationQuery->where('id', (int) $this->option('location-id'));
        }
        $locations = $locationQuery->limit(max(1, (int) $this->option('limit')))->get();
        $locationIds = $locations->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $dryRun = (bool) $this->option('dry-run');

        $issueResult = $dryRun
            ? ['issues_created' => 0, 'issues_updated' => 0, 'actions_prepared' => 0, 'outcomes_updated' => 0, 'ai_calls' => 0]
            : $issues->refresh($tenant, $locationIds);

        $this->line(sprintf(
            'ISSUES: created=%d updated=%d actions_prepared=%d outcomes_updated=%d AI_CALLS=%d',
            $issueResult['issues_created'],
            $issueResult['issues_updated'],
            $issueResult['actions_prepared'],
            $issueResult['outcomes_updated'],
            $issueResult['ai_calls'],
        ));

        foreach ($locations as $location) {
            $decision = $growth->decisionFor($location);
            $sourceHealth = app(CustomerDataSourceHealthService::class)->healthForLocation($location);
            $this->line(sprintf(
                'GROWTH: %s · %s · reviews30d=%d · action=%s · source=%s',
                $location->name,
                $decision['state'],
                $decision['signals']['reviews_last_30d'],
                $decision['action_type'],
                $sourceHealth['state'],
            ));

            if (! $dryRun) {
                $minEligible = max(1, (int) ($this->option('min-eligible') ?? config('services.greplio.review_growth.min_eligible_recipients', 3)));
                $audience = app(ReviewRequestAudienceService::class)->countsForLocation($location);
                $eligible = max($audience['eligible_email'] ?? 0, $audience['eligible_sms'] ?? 0);

                if ($decision['action_type'] === ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN && $eligible < $minEligible) {
                    $this->line(sprintf('  CAMPAIGN_SKIPPED_BELOW_MINIMUM_AUDIENCE (eligible=%d < min=%d)', $eligible, $minEligible));

                    continue;
                }

                $prepared = $campaigns->prepareFor($tenant, $location, $decision, dryRun: false);
                if (in_array($prepared['status'], [ReviewGrowthCampaignPreparationService::STATUS_PREPARED], true)) {
                    $this->line('  CAMPAIGN_PREPARED #'.$prepared['campaign_id'].' (draft, nothing sent)');
                } elseif ($prepared['status'] === ReviewGrowthCampaignPreparationService::STATUS_ALREADY_PREPARED) {
                    $this->line('  CAMPAIGN_ALREADY_PREPARED #'.$prepared['campaign_id']);
                } elseif ($prepared['status'] === ReviewGrowthCampaignPreparationService::STATUS_BLOCKED) {
                    $this->line('  CAMPAIGN_BLOCKED ('.($prepared['reason'] ?? 'unknown').')');
                }
            }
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
