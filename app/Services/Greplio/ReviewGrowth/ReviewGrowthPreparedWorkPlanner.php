<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Models\Location;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;

/**
 * Step 32C.1 — shadow preparation planning.
 *
 * The planner only runs when the OPPORTUNITY decision warrants action, and it
 * acts on the deterministic EXECUTION state. Nothing is written to production:
 * the existing preparation service is called in dry-run mode only.
 */
class ReviewGrowthPreparedWorkPlanner
{
    public const WOULD_CREATE = 'WOULD_CREATE';

    public const WOULD_REUSE = 'WOULD_REUSE';

    public const WOULD_UPDATE = 'WOULD_UPDATE';

    public const NO_ACTION = 'NO_ACTION';

    public function __construct(
        private readonly ReviewGrowthCampaignPreparationService $preparation,
        private readonly ReviewGrowthExecutionReadiness $execution,
    ) {}

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $opportunity
     * @param  array<string, mixed>  $execution
     * @return array<string, mixed>
     */
    public function plan(Location $location, array $opportunity, array $execution, array $packet): array
    {
        $decision = (string) ($opportunity['decision'] ?? '');

        $base = [
            'opportunity_decision' => $decision,
            'execution_state' => (string) ($execution['state'] ?? ReviewGrowthExecutionReadiness::NOT_APPLICABLE),
            'eligible_recipients' => (int) ($execution['eligible_customers'] ?? 0),
            'channel' => (string) ($execution['channel'] ?? ''),
            'approval_required' => true,
            'sent' => false,
        ];

        if ($decision !== 'ACTION_WARRANTED') {
            return array_merge($base, [
                'outcome' => self::NO_ACTION,
                'reason' => 'opportunity_not_action_warranted',
                'target_campaign_id' => null,
                'would_reuse' => false,
                'would_update' => false,
            ]);
        }

        $reuse = $this->execution->reuseState($packet);

        if (($execution['state'] ?? null) === ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED) {
            return array_merge($base, [
                'outcome' => $reuse['would_update'] ? self::WOULD_UPDATE : self::WOULD_REUSE,
                'reason' => (string) ($execution['reason'] ?? 'campaign_already_prepared'),
                'target_campaign_id' => $reuse['campaign_id'],
                'would_reuse' => true,
                'would_update' => $reuse['would_update'],
            ]);
        }

        if (($execution['state'] ?? null) === ReviewGrowthExecutionReadiness::RECENT_CAMPAIGN_COOLDOWN) {
            return array_merge($base, [
                'outcome' => self::NO_ACTION,
                'reason' => 'recent_campaign_cooldown',
                'target_campaign_id' => null,
                'would_reuse' => false,
                'would_update' => false,
            ]);
        }

        if (($execution['state'] ?? null) !== ReviewGrowthExecutionReadiness::READY_TO_PREPARE) {
            return array_merge($base, [
                'outcome' => self::NO_ACTION,
                'reason' => (string) ($execution['reason'] ?? 'execution_not_ready'),
                'target_campaign_id' => null,
                'would_reuse' => false,
                'would_update' => false,
            ]);
        }

        $simulation = $this->preparation->prepareFor(
            $location->tenant,
            $location,
            [
                'action_type' => ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN,
                'state' => 'ACTION_WARRANTED',
                'signals' => (array) ($packet['reviews'] ?? []),
            ],
            dryRun: true,
        );

        $outcome = match ($simulation['status'] ?? null) {
            ReviewGrowthCampaignPreparationService::STATUS_PREPARED => self::WOULD_CREATE,
            ReviewGrowthCampaignPreparationService::STATUS_ALREADY_PREPARED => self::WOULD_REUSE,
            default => self::NO_ACTION,
        };

        return array_merge($base, [
            'outcome' => $outcome,
            'reason' => (string) ($simulation['reason'] ?? $simulation['status'] ?? 'unknown'),
            'target_campaign_id' => isset($simulation['campaign_id']) ? (int) $simulation['campaign_id'] : null,
            'dry_run' => true,
            'copy_source' => $simulation['copy_source'] ?? null,
            'would_reuse' => $outcome === self::WOULD_REUSE,
            'would_update' => false,
        ]);
    }
}
