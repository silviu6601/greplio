<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestCampaignStatus;
use App\Models\Review;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Step 8A — factual post-campaign review observation.
 *
 * Compares like-for-like windows before/after an activated campaign. The
 * observation is reported with TEMPORAL_ASSOCIATION only; Greplio never
 * claims the campaign caused a review, generated a review, or produced ROI.
 */
class ReviewRequestCampaignOutcomeService
{
    public const STATE_AWAITING_SEND = 'awaiting_send';

    public const STATE_SENDING = 'sending';

    public const STATE_AWAITING_REVIEW_DATA = 'awaiting_review_data';

    public const STATE_REVIEW_ACTIVITY_OBSERVED = 'review_activity_observed';

    public const STATE_NO_MEASURABLE_CHANGE = 'no_measurable_change';

    public const STATE_INSUFFICIENT_DATA = 'insufficient_data';

    /**
     * @return array<string, mixed>
     */
    public function outcomeFor(ReviewRequestCampaign $campaign): array
    {
        $durationDays = max(1, (int) config('services.greplio.review_growth.campaign_duration_days', 30));
        $start = $campaign->campaign_started_at
            ?? $campaign->campaignRecipients()->min('sent_at')
            ?? $campaign->approved_at;

        if ($start === null) {
            return $this->result($campaign, self::STATE_AWAITING_SEND, 'none', null, null, null);
        }

        if ($campaign->status === ReviewRequestCampaignStatus::SENDING) {
            return $this->result($campaign, self::STATE_SENDING, 'temporal_association', null, null, $start);
        }

        $start = Carbon::parse($start);
        $baselineFrom = $start->copy()->subDays($durationDays);
        $postTo = $start->copy()->addDays($durationDays);
        $baseline = $this->reviewCount($campaign, $baselineFrom, $start);
        $post = $this->reviewCount($campaign, $start, $postTo);
        $windowComplete = now('UTC')->gte($postTo);
        $hasAnyReviews = Review::query()
            ->where('tenant_id', $campaign->tenant_id)
            ->where('location_id', $campaign->location_id)
            ->exists();

        if (! $hasAnyReviews) {
            return $this->result($campaign, self::STATE_INSUFFICIENT_DATA, 'temporal_association', $baseline, $post, $start);
        }

        if (! $windowComplete) {
            return $this->result($campaign, self::STATE_AWAITING_REVIEW_DATA, 'temporal_association', $baseline, $post, $start);
        }

        $state = $post > $baseline
            ? self::STATE_REVIEW_ACTIVITY_OBSERVED
            : self::STATE_NO_MEASURABLE_CHANGE;

        return $this->result($campaign, $state, 'temporal_association', $baseline, $post, $start);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioOutcome(Tenant $tenant, array $locationIds): array
    {
        $campaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->get();

        $outcomes = $campaigns->map(fn (ReviewRequestCampaign $campaign): array => $this->outcomeFor($campaign));

        return [
            'campaigns_with_observation' => $outcomes->filter(fn (array $row): bool => $row['state'] === self::STATE_REVIEW_ACTIVITY_OBSERVED)->count(),
            'campaigns_awaiting_review_data' => $outcomes->filter(fn (array $row): bool => $row['state'] === self::STATE_AWAITING_REVIEW_DATA)->count(),
            'reviews_observed_after_campaign' => (int) $outcomes->sum('post_reviews'),
            'reviews_in_baseline_windows' => (int) $outcomes->sum('baseline_reviews'),
            'attribution_available' => false,
            'causality_claimed' => false,
        ];
    }

    private function reviewCount(ReviewRequestCampaign $campaign, Carbon $from, Carbon $to): int
    {
        return Review::query()
            ->where('tenant_id', $campaign->tenant_id)
            ->where('location_id', $campaign->location_id)
            ->where('reviewed_at', '>=', $from)
            ->where('reviewed_at', '<', $to)
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function result(
        ReviewRequestCampaign $campaign,
        string $state,
        string $attributionLevel,
        ?int $baseline,
        ?int $post,
        ?Carbon $windowStart,
    ): array {
        $durationDays = max(1, (int) config('services.greplio.review_growth.campaign_duration_days', 30));

        return [
            'campaign_id' => (int) $campaign->id,
            'location_id' => (int) $campaign->location_id,
            'state' => $state,
            'attribution_level' => $attributionLevel,
            'baseline_reviews' => $baseline,
            'post_reviews' => $post,
            'window_started_at' => $windowStart?->toDateTimeString(),
            'window_duration_days' => $durationDays,
            'causality_claimed' => false,
            'wording' => $this->wording($state, $baseline, $post, $windowStart, $durationDays),
        ];
    }

    private function wording(string $state, ?int $baseline, ?int $post, ?Carbon $windowStart, int $durationDays): ?string
    {
        if ($state === self::STATE_AWAITING_SEND) {
            return 'The campaign has not started; no review observation window exists yet.';
        }

        if ($state === self::STATE_SENDING) {
            return 'The campaign is sending; review observation starts once sending completes.';
        }

        if ($state === self::STATE_INSUFFICIENT_DATA) {
            return 'There is not enough review history to compare windows yet.';
        }

        if ($windowStart === null) {
            return null;
        }

        if ($state === self::STATE_AWAITING_REVIEW_DATA) {
            return sprintf(
                'Baseline: %d review(s) in the %d days before the campaign; %d review(s) observed so far in the comparable post-campaign window.',
                (int) $baseline,
                $durationDays,
                (int) $post,
            );
        }

        return sprintf(
            '%d review(s) were observed in the comparable %d-day period after the campaign (baseline: %d).',
            (int) $post,
            $durationDays,
            (int) $baseline,
        );
    }
}
