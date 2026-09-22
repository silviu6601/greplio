<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;

/**
 * Step 32C — shadow preparation planning.
 *
 * Nothing is created in production: the existing preparation service is called
 * in dry-run mode, and an existing unsent Greplio-prepared campaign is always
 * preferred over a duplicate.
 */
class ReviewGrowthPreparedWorkPlanner
{
    public const WOULD_CREATE = 'WOULD_CREATE';

    public const WOULD_REUSE = 'WOULD_REUSE';

    public const WOULD_UPDATE = 'WOULD_UPDATE';

    public const NO_ACTION = 'NO_ACTION';

    public function __construct(
        private readonly ReviewGrowthCampaignPreparationService $preparation,
    ) {}

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function plan(Location $location, array $decision, array $packet): array
    {
        $openCampaignId = $packet['campaign']['open_campaign_id'] ?? null;

        /*
         * An existing unsent campaign is always reported as reuse (with its
         * exact id) — even when the decision is MONITOR — so the shadow report
         * never looks like Greplio would duplicate work.
         */
        if ($openCampaignId !== null) {
            $campaign = ReviewRequestCampaign::query()->find($openCampaignId);
            $preparedByGreplio = ($campaign?->metadata['created_by'] ?? null) === ReviewGrowthCampaignPreparationService::PREPARED_BY;
            $destinationAvailable = (bool) ($packet['destination']['review_link_available'] ?? false);

            return [
                'outcome' => $preparedByGreplio && blank($campaign?->review_url) && $destinationAvailable
                    ? self::WOULD_UPDATE
                    : self::WOULD_REUSE,
                'reason' => $preparedByGreplio ? 'existing_greplio_prepared_campaign' : 'existing_unsent_campaign',
                'target_campaign_id' => (int) $openCampaignId,
                'would_fill_review_destination' => $preparedByGreplio && blank($campaign?->review_url) && $destinationAvailable,
                'channel' => $campaign?->channel,
                'eligible_recipients' => (int) ($packet['audience']['eligible_email'] ?? 0) + (int) ($packet['audience']['eligible_sms'] ?? 0),
                'approval_required' => true,
                'sent' => false,
            ];
        }

        if (($decision['decision'] ?? null) !== 'PREPARE_REVIEW_CAMPAIGN') {
            return [
                'outcome' => self::NO_ACTION,
                'reason' => 'no_campaign_recommended',
                'target_campaign_id' => null,
                'audience' => $packet['audience']['counts'] ?? [],
            ];
        }

        $simulation = $this->preparation->prepareFor(
            $location->tenant,
            $location,
            [
                'action_type' => ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN,
                'state' => (string) ($decision['decision'] ?? 'PREPARE_REVIEW_CAMPAIGN'),
                'signals' => (array) ($packet['reviews'] ?? []),
            ],
            dryRun: true,
        );

        $outcome = match ($simulation['status'] ?? null) {
            ReviewGrowthCampaignPreparationService::STATUS_PREPARED => self::WOULD_CREATE,
            ReviewGrowthCampaignPreparationService::STATUS_ALREADY_PREPARED => self::WOULD_REUSE,
            default => self::NO_ACTION,
        };

        return [
            'outcome' => $outcome,
            'reason' => (string) ($simulation['reason'] ?? $simulation['status'] ?? 'unknown'),
            'target_campaign_id' => isset($simulation['campaign_id']) ? (int) $simulation['campaign_id'] : null,
            'dry_run' => true,
            'channel' => $simulation['channel'] ?? null,
            'copy_source' => $simulation['copy_source'] ?? null,
            'eligible_recipients' => (int) ($packet['audience']['eligible_email'] ?? 0) + (int) ($packet['audience']['eligible_sms'] ?? 0),
            'approval_required' => true,
            'sent' => false,
        ];
    }
}
