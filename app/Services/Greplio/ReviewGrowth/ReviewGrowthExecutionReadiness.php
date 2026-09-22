<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\ReviewRequestChannel;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;

/**
 * Step 32C.1 — deterministic EXECUTION readiness.
 *
 * Evaluated only after the reputation opportunity decision, and never sent to
 * the model. It reuses the existing production facts and services (campaign
 * rows, the audience service's eligibility counts, the sending readiness
 * service, and the review-destination resolver) instead of inventing a
 * parallel readiness system.
 */
class ReviewGrowthExecutionReadiness
{
    public const READY_TO_PREPARE = 'READY_TO_PREPARE';

    public const CAMPAIGN_ALREADY_PREPARED = 'CAMPAIGN_ALREADY_PREPARED';

    public const RECENT_CAMPAIGN_COOLDOWN = 'RECENT_CAMPAIGN_COOLDOWN';

    public const NEED_CUSTOMERS = 'NEED_CUSTOMERS';

    public const SENDER_NEEDS_SETUP = 'SENDER_NEEDS_SETUP';

    public const DESTINATION_NEEDS_SETUP = 'DESTINATION_NEEDS_SETUP';

    public const NOT_APPLICABLE = 'NOT_APPLICABLE';

    public function __construct(
        private readonly ReviewRequestSendingReadinessService $sendingReadiness,
    ) {}

    /**
     * @param  array<string, mixed>  $packet
     * @return array{state: string, reason: string, channel: string, eligible_customers: int, campaign_id: int|null, campaign_status: string|null, sender_ready: bool, destination_ready: bool, facts: array<string, mixed>}
     */
    public function evaluate(Location $location, string $opportunityDecision, array $packet): array
    {
        $channel = (string) config('services.greplio.review_growth.default_channel', ReviewRequestChannel::EMAIL);
        $audience = (array) $packet['audience'];
        $eligible = (int) $audience['eligible_email'] + (int) $audience['eligible_sms'];
        $campaign = (array) $packet['campaign'];
        $destinationReady = (bool) ($packet['destination']['review_link_available'] ?? false);
        $cooldownWindowDays = (int) ($packet['reviews']['cooldown_window_days']
            ?? config('services.greplio.review_request_sending.recipient_cooldown_days', 90));

        $tenant = $location->tenant;
        $setting = $tenant instanceof Tenant ? $tenant->reviewRequestSendingSetting : null;
        $setting = $setting instanceof ReviewRequestSendingSetting ? $setting : null;
        $senderResult = $channel === ReviewRequestChannel::SMS
            ? $this->sendingReadiness->checkSmsSetting($setting)
            : $this->sendingReadiness->checkEmailSetting($setting);
        $senderReady = (bool) $senderResult['is_ready'];

        $base = [
            'channel' => $channel,
            'eligible_customers' => $eligible,
            'campaign_id' => $campaign['open_campaign_id'] !== null ? (int) $campaign['open_campaign_id'] : null,
            'campaign_status' => $campaign['open_campaign_status'],
            'sender_ready' => $senderReady,
            'destination_ready' => $destinationReady,
            'facts' => [
                'eligible_email' => (int) $audience['eligible_email'],
                'eligible_sms' => (int) $audience['eligible_sms'],
                'open_campaign_id' => $campaign['open_campaign_id'],
                'open_campaign_status' => $campaign['open_campaign_status'],
                'open_campaign_prepared_by' => $campaign['open_campaign_prepared_by'],
                'days_since_last_send' => $campaign['days_since_last_send'],
                'cooldown_window_days' => $cooldownWindowDays,
                'sender_ready' => $senderReady,
                'sender_errors' => array_values((array) $senderResult['errors']),
                'destination_ready' => $destinationReady,
                'source' => 'existing_review_request_services',
            ],
        ];

        /*
         * Execution is only meaningful once the reputation evidence actually
         * warrants asking customers for feedback.
         */
        if ($opportunityDecision !== 'ACTION_WARRANTED') {
            return array_merge($base, [
                'state' => self::NOT_APPLICABLE,
                'reason' => 'opportunity_not_action_warranted',
            ]);
        }

        if ($campaign['open_campaign_id'] !== null) {
            return array_merge($base, [
                'state' => self::CAMPAIGN_ALREADY_PREPARED,
                'reason' => ($campaign['open_campaign_prepared_by'] ?? null) === ReviewGrowthCampaignPreparationService::PREPARED_BY
                    ? 'greplio_prepared_campaign_waiting'
                    : 'unsent_campaign_waiting',
            ]);
        }

        if ($campaign['days_since_last_send'] !== null && (int) $campaign['days_since_last_send'] < $cooldownWindowDays) {
            return array_merge($base, [
                'state' => self::RECENT_CAMPAIGN_COOLDOWN,
                'reason' => 'campaign_sent_within_cooldown_window',
            ]);
        }

        if ($eligible === 0) {
            return array_merge($base, [
                'state' => self::NEED_CUSTOMERS,
                'reason' => 'no_consented_eligible_customers',
            ]);
        }

        if (! $senderReady) {
            return array_merge($base, [
                'state' => self::SENDER_NEEDS_SETUP,
                'reason' => 'sender_not_ready',
            ]);
        }

        if (! $destinationReady) {
            return array_merge($base, [
                'state' => self::DESTINATION_NEEDS_SETUP,
                'reason' => 'review_destination_missing',
            ]);
        }

        return array_merge($base, [
            'state' => self::READY_TO_PREPARE,
            'reason' => 'customers_sender_and_destination_ready',
        ]);
    }

    /**
     * Whether Greplio would reuse an existing unsent campaign instead of
     * creating a duplicate (execution fact, computed without any AI call).
     *
     * @param  array<string, mixed>  $packet
     * @return array{campaign_id: int|null, would_reuse: bool, would_update: bool}
     */
    public function reuseState(array $packet): array
    {
        $campaignId = $packet['campaign']['open_campaign_id'] ?? null;

        if ($campaignId === null) {
            return ['campaign_id' => null, 'would_reuse' => false, 'would_update' => false];
        }

        $campaign = ReviewRequestCampaign::query()->find($campaignId);
        $destinationAvailable = (bool) ($packet['destination']['review_link_available'] ?? false);
        $wouldUpdate = $campaign !== null && blank($campaign->review_url) && $destinationAvailable;

        return [
            'campaign_id' => (int) $campaignId,
            'would_reuse' => true,
            'would_update' => $wouldUpdate,
        ];
    }
}
