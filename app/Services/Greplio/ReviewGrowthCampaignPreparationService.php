<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAiTask;
use App\Constants\ReviewRequestCampaignStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 6A — bounded Review Growth campaign preparation (draft only).
 *
 * Reuses the EXISTING ReviewRequestCampaign engine: one DRAFT campaign per
 * eligible location, neutral request message, zero recipients, no automatic
 * send. AI may only write the neutral copy (subordinate gate, default off);
 * eligibility, channel, audience, and compliance stay deterministic.
 */
class ReviewGrowthCampaignPreparationService
{
    public const PREPARED_BY = 'greplio_review_growth_manager';

    public const STATUS_PREPARED = 'prepared';

    public const STATUS_ALREADY_PREPARED = 'already_prepared';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function prepareFor(Tenant $tenant, Location $location, array $decision, bool $dryRun = false): array
    {
        if (! in_array($decision['action_type'], [
            ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN,
            ReviewGrowthManagerDecisionService::ACTION_USE_QR,
        ], true)) {
            return [
                'status' => self::STATUS_BLOCKED,
                'reason' => 'not_eligible_for_campaign',
                'location_id' => (int) $location->id,
            ];
        }

        $existing = $this->preparedCampaign($location);
        if ($existing !== null) {
            return [
                'status' => self::STATUS_ALREADY_PREPARED,
                'campaign_id' => (int) $existing->id,
                'location_id' => (int) $location->id,
                'campaign' => $existing->toArray(),
            ];
        }

        $recentRejected = ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('metadata->created_by', self::PREPARED_BY)
            ->where('status', ReviewRequestCampaignStatus::CANCELLED)
            ->where('created_at', '>=', now()->subDays((int) config('services.greplio.review_request_sending.recipient_cooldown_days', 90)))
            ->latest('id')
            ->first();

        if ($recentRejected !== null) {
            return [
                'status' => self::STATUS_BLOCKED,
                'reason' => 'recent_cancelled_campaign',
                'campaign_id' => (int) $recentRejected->id,
                'location_id' => (int) $location->id,
            ];
        }

        if ($dryRun) {
            $audience = app(ReviewRequestAudienceService::class);
            $counts = $audience->countsForLocation($location);

            return [
                'status' => self::STATUS_PREPARED,
                'dry_run' => true,
                'location_id' => (int) $location->id,
                'channel' => (string) config('services.greplio.review_growth.default_channel', 'email'),
                'copy_source' => (bool) config('services.greplio.review_growth.ai_copy_enabled', false) ? 'ai' : 'deterministic',
                'expected_campaign_id' => null,
                'audience' => $counts,
            ];
        }

        $copy = $this->requestCopy($location);
        $message = trim($copy['message'])."\n\n{{Review Link}}";

        try {
            $campaign = ReviewRequestCampaign::create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'name' => __('Review growth — :location', ['location' => $location->name]),
                'channel' => (string) config('services.greplio.review_growth.default_channel', 'email'),
                'status' => ReviewRequestCampaignStatus::DRAFT,
                'subject' => __('We\'d appreciate your feedback'),
                'message_body' => $message,
                'review_url' => $this->reviewUrl($location) ?? '',
                'review_url_source' => $this->reviewUrl($location) !== null ? 'google_place_id' : null,
                'total_recipients' => 0,
                'eligible_recipients_count' => 0,
                'sent_count' => 0,
                'skipped_count' => 0,
                'failed_count' => 0,
                'metadata' => [
                    'created_by' => self::PREPARED_BY,
                    'manager_reason' => $decision['state'],
                    'signals' => $decision['signals'],
                    'qr_asset_available' => ($decision['qr_asset'] ?? null) !== null,
                    'copy_source' => $copy['source'],
                    'compliance' => [
                        'neutral_request' => true,
                        'no_5_star_ask' => true,
                        'no_incentive' => true,
                        'no_positive_only_filter' => true,
                    ],
                ],
            ]);

            app(ReviewRequestCampaignService::class)->syncAudienceFromRecipients($campaign->refresh());

            Log::info('greplio.review_growth.campaign_prepared', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'campaign_id' => (int) $campaign->id,
                'copy_source' => $copy['source'],
                'ai_usage' => $copy['usage'] ?? null,
            ]);

            return [
                'status' => self::STATUS_PREPARED,
                'campaign_id' => (int) $campaign->id,
                'location_id' => (int) $location->id,
                'campaign' => $campaign->toArray(),
                'copy_source' => $copy['source'],
                'ai_usage' => $copy['usage'] ?? null,
                'sent' => false,
                'audience' => app(ReviewRequestAudienceService::class)->countsForLocation($location),
            ];
        } catch (Throwable $exception) {
            Log::warning('greplio.review_growth.campaign_prepare_failed', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
            ]);

            return [
                'status' => self::STATUS_FAILED,
                'failure_code' => 'persistence',
                'location_id' => (int) $location->id,
            ];
        }
    }

    /**
     * @return array{message: string, source: string, usage?: array<string, mixed>}
     */
    private function requestCopy(Location $location): array
    {
        if ((bool) config('services.greplio.review_growth.ai_copy_enabled', false)) {
            try {
                $result = $this->router->run(
                    GreplioAiTask::MANAGER_REASONING,
                    [
                        'system' => 'Write ONE neutral, compliant Google review request message in the business language. Return ONLY a JSON object with a single field "message". It must ask for honest feedback, must not ask for 5 stars, must not incentivize, must not filter by sentiment, and must not mention review gating. Keep it 1-2 sentences.',
                        'messages' => [[
                            'role' => 'user',
                            'content' => json_encode([
                                'business_name' => $location->name,
                                'language' => (string) config('services.greplio.local_visibility.language_name', 'English'),
                            ], JSON_UNESCAPED_UNICODE),
                        ]],
                    ],
                    [
                        'structured' => true,
                        'schema_name' => 'review_request_message',
                        'schema' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['message'],
                            'properties' => ['message' => ['type' => 'string']],
                        ],
                        'max_output_tokens' => 800,
                    ],
                );
                $structured = is_array($result->structured) ? $result->structured : [];
                $message = trim((string) ($structured['message'] ?? ''));
                if ($message !== '') {
                    return [
                        'message' => $message,
                        'source' => 'ai',
                        'usage' => [
                            'provider' => $result->provider,
                            'model' => $result->model,
                            'input_tokens' => $result->inputTokens,
                            'output_tokens' => $result->outputTokens,
                            'request_id' => $result->requestId,
                        ],
                    ];
                }
            } catch (GreplioAiException|Throwable) {
                // Deterministic fallback; never let copy generation block.
            }
        }

        return [
            'message' => __('Thanks for visiting :name. We\'d appreciate your honest feedback about your experience.', ['name' => $location->name]),
            'source' => 'deterministic',
        ];
    }

    private function preparedCampaign(Location $location): ?ReviewRequestCampaign
    {
        return ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', ['draft', 'ready'])
            ->where('metadata->created_by', self::PREPARED_BY)
            ->latest('id')
            ->first();
    }

    private function reviewUrl(Location $location): ?string
    {
        $identity = ExternalLocationIdentity::query()
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->orderByDesc('last_verified_at')
            ->first();

        if ($identity === null || blank($identity->place_id)) {
            return null;
        }

        return 'https://search.google.com/local/writereview?placeid='.urlencode((string) $identity->place_id);
    }
}
