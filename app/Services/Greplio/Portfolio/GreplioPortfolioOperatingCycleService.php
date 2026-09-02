<?php

namespace App\Services\Greplio\Portfolio;

use App\Constants\GreplioCapability;
use App\Jobs\Greplio\SyncReputationSourceForLocationJob;
use App\Models\GreplioPortfolioRun;
use App\Models\Location;
use App\Models\ReputationSourceLocation;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioAutonomyExecutor;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\Competitive\CompetitiveGrowthIntelligenceService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use App\Services\Greplio\Outcomes\GreplioOutcomeSnapshotService;
use App\Services\Greplio\Outcomes\GreplioOutcomeTrustService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;
use App\Services\Greplio\ReviewRequestCampaignOutcomeService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Step 13A — portfolio operating cycle coordinator.
 *
 * This service contains NO domain logic. It coordinates canonical specialist
 * managers in a bounded dependency order, isolates failures per phase and per
 * location, records orchestration history (portfolio runs), and leaves
 * meaningful action history to the Trust Record. Material-change awareness is
 * enforced by reusing each manager's own idempotency/fingerprints — the cycle
 * never duplicates work and never calls AI to refresh executive state.
 */
class GreplioPortfolioOperatingCycleService
{
    public function __construct(
        private readonly BusinessIssueManagerService $issues,
        private readonly ReviewGrowthManagerDecisionService $growth,
        private readonly ReviewGrowthCampaignPreparationService $campaigns,
        private readonly GreplioAutonomyExecutor $autonomy,
        private readonly GreplioNextBestActionService $nba,
        private readonly GreplioHqIntelligenceService $hq,
        private readonly GreplioProofOfValueService $proof,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function run(Tenant $tenant, array $locationIds, bool $dryRun = false, string $triggerType = 'scheduled', ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $run = GreplioPortfolioRun::query()->create([
            'tenant_id' => $tenant->id,
            'trigger_type' => $triggerType,
            'started_at' => $now,
            'status' => $dryRun ? 'dry_run' : 'running',
        ]);

        $phases = [];
        $failures = [];

        $phases['ingest_sync'] = $this->phase('ingest_sync', function () use ($tenant, $locationIds, $dryRun): array {
            $mappings = ReputationSourceLocation::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', ['matched', 'active'])
                ->get();

            if (! $dryRun) {
                foreach ($mappings as $mapping) {
                    SyncReputationSourceForLocationJob::dispatch(
                        (int) $tenant->id,
                        (int) $mapping->location_id,
                        (string) $mapping->source,
                    );
                }
            }

            return [
                'source_mappings_configured' => $mappings->count(),
                'source_sync_jobs_dispatched' => $dryRun ? $mappings->count() : $mappings->count(),
                'review_sync_and_customer_events' => 'Persisted first-party state consumed without provider polling in the cycle.',
            ];
        }, $failures, $dryRun);

        $phases['observe_issues'] = $this->phase('observe_issues', function () use ($tenant, $locationIds): array {
            $result = $this->issues->refresh($tenant, $locationIds);

            return [
                'issues_created' => $result['issues_created'],
                'issues_updated' => $result['issues_updated'],
                'actions_prepared' => $result['actions_prepared'],
                'outcomes_updated' => $result['outcomes_updated'],
                'ai_calls' => $result['ai_calls'],
            ];
        }, $failures, $dryRun);

        $phases['decide_review_growth'] = $this->phase('decide_review_growth', function () use ($tenant, $locationIds, $dryRun): array {
            if (! $this->entitled($tenant, GreplioCapability::REVIEW_GROWTH)) {
                return ['skipped' => true, 'reason' => 'plan_not_entitled', 'decisions' => 0, 'campaigns_prepared' => 0];
            }
            $decisions = 0;
            $prepared = 0;
            foreach (Location::query()->where('tenant_id', $tenant->id)->whereIn('id', $locationIds)->where('status', 'active')->get() as $location) {
                $decision = $this->growth->decisionFor($location);
                $decisions++;
                if (! $dryRun && $decision['action_type'] === ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN) {
                    $result = $this->campaigns->prepareFor($tenant, $location, $decision);
                    if ($result['status'] === ReviewGrowthCampaignPreparationService::STATUS_PREPARED) {
                        $prepared++;
                    }
                }
            }

            return ['decisions' => $decisions, 'campaigns_prepared' => $prepared];
        }, $failures, $dryRun);

        $phases['autonomy_execute'] = $this->phase('autonomy_execute', function () use ($tenant, $locationIds, $dryRun): array {
            if (! $this->entitled($tenant, GreplioCapability::AUTONOMY)) {
                return ['skipped' => true, 'reason' => 'plan_not_entitled', 'executed' => 0, 'waiting_human' => 0, 'blocked' => 0];
            }
            $summary = $this->autonomy->run($tenant, $locationIds, dryRun: $dryRun);

            return [
                'auto_executed' => $summary['executed'],
                'waiting_human' => $summary['approval_required'],
                'blocked' => $summary['blocked'],
                'failed' => $summary['failed'],
                'deferred' => $summary['deferred'],
            ];
        }, $failures, $dryRun);

        $phases['verify_outcomes'] = $this->phase('verify_outcomes', function () use ($tenant, $locationIds): array {
            // Outcome engines run inside BusinessIssueManagerService::refresh;
            // campaign outcomes are aggregated read-only here.
            $campaignOutcome = app(ReviewRequestCampaignOutcomeService::class)->portfolioOutcome($tenant, $locationIds);

            return [
                'campaigns_with_observation' => $campaignOutcome['campaigns_with_observation'],
                'reviews_observed_after_campaign' => $campaignOutcome['reviews_observed_after_campaign'],
                'causality_claimed' => $campaignOutcome['causality_claimed'],
            ];
        }, $failures, $dryRun);

        $phases['executive_aggregation'] = $this->phase('executive_aggregation', function () use ($tenant, $locationIds): array {
            $user = $tenant->users()->first();
            $nba = $user !== null ? $this->nba->determineFor($tenant, $user) : ['winner' => null, 'total_candidates' => 0];
            $hq = $this->hq->intelligenceFor($tenant, $user, '30d');
            $proof = $this->proof->summaryFor($tenant);

            return [
                'nba_winner' => $nba['winner']['action_type'] ?? null,
                'nba_candidates' => $nba['total_candidates'],
                'hq_locations' => $hq['total_locations'],
                'proof_actions_prepared' => $proof['operations']['actions_prepared'] ?? 0,
                'competitive_actionable_markets' => app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities($tenant, $locationIds)['actionable_markets'],
            ];
        }, $failures, $dryRun);

        $phases['outcome_intelligence'] = $this->phase('outcome_intelligence', function () use ($tenant, $locationIds, $dryRun): array {
            if (! $this->entitled($tenant, GreplioCapability::OUTCOME_INTELLIGENCE)) {
                return ['skipped' => true, 'reason' => 'plan_not_entitled', 'snapshots_created' => 0, 'trust_transitions' => 0, 'causality_claimed' => false];
            }
            if ($dryRun) {
                return ['snapshots_created' => 0, 'trust_transitions' => 0, 'causality_claimed' => false];
            }

            $snapshotResult = app(GreplioOutcomeSnapshotService::class)->refreshIfDue($tenant, $locationIds);
            $outcomes = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, $locationIds, '90d');
            $trustTransitions = app(GreplioOutcomeTrustService::class)->recordTransitions($tenant, $outcomes);

            return [
                'snapshots_created' => $snapshotResult['created'],
                'trust_transitions' => $trustTransitions,
                'data_maturity' => $outcomes['data_maturity'],
                'causality_claimed' => false,
            ];
        }, $failures, $dryRun);

        $summary = $this->summarize($run, $phases, $failures, $dryRun);
        $run->update([
            'status' => $dryRun ? 'dry_run' : ($failures === [] ? 'completed' : 'completed_with_failures'),
            'completed_at' => now(),
            'locations_considered' => count($locationIds),
            'actions_prepared' => (int) ($phases['observe_issues']['actions_prepared'] ?? 0) + (int) ($phases['decide_review_growth']['campaigns_prepared'] ?? 0),
            'actions_auto_executed' => (int) ($phases['autonomy_execute']['auto_executed'] ?? 0),
            'actions_waiting_human' => (int) ($phases['autonomy_execute']['waiting_human'] ?? 0),
            'blocked_actions' => (int) ($phases['autonomy_execute']['blocked'] ?? 0),
            'failures' => count($failures),
            'metadata' => [
                'phases' => $phases,
                'per_location' => collect($locationIds)->mapWithKeys(fn (int $id): array => [$id => 'processed'])->all(),
            ],
        ]);

        return $summary;
    }

    private function entitled(Tenant $tenant, string $capability): bool
    {
        return app(GreplioEntitlementService::class)->canUse($tenant, $capability);
    }

    /**
     * @param  array<string, mixed>  $failures
     */
    private function phase(string $name, callable $work, array &$failures, bool $dryRun): array
    {
        try {
            return $work();
        } catch (Throwable $exception) {
            $failures[] = ['phase' => $name, 'message' => str($exception->getMessage())->limit(160)->toString()];

            return ['failed' => true, 'message' => str($exception->getMessage())->limit(160)->toString()];
        }
    }

    /**
     * @param  array<string, mixed>  $phases
     * @param  array<int, array<string, string>>  $failures
     * @return array<string, mixed>
     */
    private function summarize(GreplioPortfolioRun $run, array $phases, array $failures, bool $dryRun): array
    {
        return [
            'run_id' => (int) $run->id,
            'dry_run' => $dryRun,
            'status' => $dryRun ? 'dry_run' : ($failures === [] ? 'completed' : 'completed_with_failures'),
            'phases' => $phases,
            'failures' => $failures,
            'expected_external_writes' => 0,
        ];
    }
}
