<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\Greplio\ReviewRequestAudienceService;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;
use Illuminate\Support\Carbon;

/**
 * Step 32C — one canonical, deterministic Review Growth evidence packet.
 *
 * Authoritative sources only:
 * - owner rating / total review count: latest BusinessProfileSnapshot
 *   (the verified Google profile), never calculated from sampled review rows;
 * - review history / recency / velocity: stored Review rows (recent activity);
 * - competitor evidence: Local Visibility observations that actually exist;
 * - campaign state, eligible customers, review destination and location context:
 *   the existing Review Request tables and services.
 *
 * No AI owns any number in this packet.
 */
class ReviewGrowthEvidenceBuilder
{
    public function __construct(
        private readonly ReviewRequestAudienceService $audience,
        private readonly LocalVisibilityMetricsService $visibility,
        private readonly ReviewRequestReviewLinkResolver $linkResolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function packet(Location $location): array
    {
        $profile = $this->profile($location);
        $reviews = $this->reviewActivity($location);
        $competitors = $this->competitorEvidence($location);
        $audience = $this->audienceEvidence($location);
        $campaign = $this->campaignEvidence($location);

        return [
            'location' => [
                'location_id' => (int) $location->id,
                'name' => (string) $location->name,
                'city' => (string) ($location->city ?? ''),
                'country' => (string) ($location->country ?? ''),
                'status' => (string) $location->status,
                'language' => 'English',
            ],
            'profile' => $profile,
            'reviews' => $reviews,
            'competitors' => $competitors,
            'audience' => $audience,
            'campaign' => $campaign,
            'destination' => $this->destinationEvidence($location),
            'gaps' => $this->gaps($profile, $competitors),
            'freshness' => $this->freshness($profile, $reviews),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        return [
            'rating' => $snapshot?->rating !== null ? round((float) $snapshot->rating, 2) : null,
            'total_reviews' => $snapshot?->review_count !== null ? (int) $snapshot->review_count : null,
            'primary_category' => $snapshot?->primary_category,
            'is_claimed' => $snapshot?->is_claimed,
            'synced_at' => self::asCarbon($snapshot?->getAttribute('synced_at'))?->toIso8601String(),
            'snapshot_id' => $snapshot?->id,
            'source' => 'business_profile_snapshot.latest',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewActivity(Location $location): array
    {
        $rows = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('reviewed_at')
            ->orderBy('reviewed_at')
            ->get(['id', 'rating', 'reviewed_at']);

        $count = fn (?Carbon $from, ?Carbon $to = null): int => $rows
            ->filter(function (Review $review) use ($from, $to): bool {
                $at = self::asCarbon($review->getAttribute('reviewed_at'));

                if ($at === null) {
                    return false;
                }

                if ($from !== null && $at->lt($from)) {
                    return false;
                }

                return $to === null || $at->lt($to);
            })
            ->count();

        $latestAt = self::asCarbon($rows->last()?->getAttribute('reviewed_at'));
        $firstAt = self::asCarbon($rows->first()?->getAttribute('reviewed_at'));
        $windowDays = max(1, (int) config('services.greplio.review_request_sending.recipient_cooldown_days', 90));

        return [
            'history_rows' => $rows->count(),
            'history_first_observed_at' => $firstAt?->toIso8601String(),
            'history_span_days' => $firstAt !== null && $latestAt !== null
                ? max(0, (int) $firstAt->diffInDays($latestAt))
                : null,
            'latest_review_at' => $latestAt?->toIso8601String(),
            'days_since_latest_review' => $latestAt !== null ? max(0, (int) $latestAt->diffInDays(now())) : null,
            'reviews_last_7d' => $count(now()->subDays(7)),
            'reviews_last_30d' => $count(now()->subDays(30)),
            'reviews_last_90d' => $count(now()->subDays(90)),
            'previous_30d' => $count(now()->subDays(60), now()->subDays(30)),
            'previous_90d' => $count(now()->subDays(180), now()->subDays(90)),
            'velocity_per_day_30d' => round($count(now()->subDays(30)) / 30, 3),
            'velocity_per_day_90d' => round($count(now()->subDays(90)) / 90, 3),
            'velocity_per_day_previous_90d' => round($count(now()->subDays(180), now()->subDays(90)) / 90, 3),
            'average_rating_recent' => $rows
                ->filter(fn (Review $review): bool => (self::asCarbon($review->getAttribute('reviewed_at'))?->gte(now()->subDays(90))) === true)
                ->avg('rating') !== null
                ? round((float) $rows
                    ->filter(fn (Review $review): bool => (self::asCarbon($review->getAttribute('reviewed_at'))?->gte(now()->subDays(90))) === true)
                    ->avg('rating'), 2)
                : null,
            'source' => 'review_rows.recent_activity_only',
            'cooldown_window_days' => $windowDays,
        ];
    }

    /**
     * Competitor evidence is only ever what Local Visibility actually observed.
     *
     * @return array<string, mixed>
     */
    private function competitorEvidence(Location $location): array
    {
        $metrics = $this->visibility->forLocation($location);
        $minOccurrences = (int) config('services.greplio.review_growth.manager.min_competitor_occurrences', 3);

        $observed = collect((array) ($metrics['competitors'] ?? []))
            ->map(fn (array $competitor): array => [
                'name' => (string) ($competitor['name'] ?? ''),
                'occurrences' => (int) ($competitor['occurrences'] ?? 0),
                'rating' => $competitor['rating'] !== null ? round((float) $competitor['rating'], 2) : null,
                'review_count' => $competitor['review_count'] !== null ? (int) $competitor['review_count'] : null,
            ])
            ->values();

        $recurring = $observed->filter(fn (array $competitor): bool => $competitor['occurrences'] >= $minOccurrences)->values();
        $withRating = $recurring->whereNotNull('rating');
        $withReviews = $recurring->whereNotNull('review_count');

        return [
            'observed_count' => $observed->count(),
            'recurring_count' => $recurring->count(),
            'min_occurrences_used' => $minOccurrences,
            'recurring' => $recurring->all(),
            'observed_ratings' => $withRating->pluck('rating')->map(fn ($value): float => (float) $value)->values()->all(),
            'observed_review_counts' => $withReviews->pluck('review_count')->map(fn ($value): int => (int) $value)->values()->all(),
            'competitor_rating_best' => $withRating->max('rating'),
            'competitor_rating_median' => $this->median($withRating->pluck('rating')->all()),
            'competitor_review_median' => $this->median($withReviews->pluck('review_count')->all()),
            'visibility_data_state' => (string) ($metrics['data_state'] ?? 'unknown'),
            'visibility_observations' => (int) ($metrics['observations_count'] ?? 0),
            'source' => 'local_visibility.observed_results_only',
        ];
    }

    /**
     * Consent/eligibility only. No sentiment, no "likely happy" ranking.
     *
     * @return array<string, mixed>
     */
    private function audienceEvidence(Location $location): array
    {
        $emailCounts = $this->audience->countsForLocation($location, null);
        $emailEligible = $this->audience->eligibleRecipientIds($location, 'email');
        $smsEligible = $this->audience->eligibleRecipientIds($location, 'sms');

        return [
            'eligible_email' => count($emailEligible),
            'eligible_sms' => count($smsEligible),
            'consented_recipients' => (int) ReviewRequestRecipient::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where(fn ($query) => $query->where('email_consent', true)->orWhere('sms_consent', true))
                ->count(),
            'counts' => $emailCounts,
            'selection_rule' => 'consent_and_eligibility_only',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function campaignEvidence(Location $location): array
    {
        $campaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('id')
            ->get();

        $open = $campaigns->firstWhere(fn (ReviewRequestCampaign $campaign): bool => in_array($campaign->status, ['draft', 'ready', 'scheduled', 'sending'], true));
        $lastSent = $campaigns->whereNotNull('last_sent_at')->sortByDesc('last_sent_at')->first();

        return [
            'total' => $campaigns->count(),
            'open_campaign_id' => $open?->id !== null ? (int) $open->id : null,
            'open_campaign_status' => $open?->status,
            'open_campaign_approved' => $open?->approved_at !== null,
            'open_campaign_prepared_by' => $open?->metadata['created_by'] ?? null,
            'last_sent_campaign_id' => $lastSent?->id !== null ? (int) $lastSent->id : null,
            'last_sent_at' => self::asCarbon($lastSent?->getAttribute('last_sent_at'))?->toIso8601String(),
            'last_sent_count' => $lastSent?->sent_count !== null ? (int) $lastSent->sent_count : null,
            'last_sent_failed' => $lastSent?->failed_count !== null ? (int) $lastSent->failed_count : null,
            'results_available' => $lastSent !== null,
            'days_since_last_send' => self::asCarbon($lastSent?->getAttribute('last_sent_at')) !== null
                ? max(0, (int) self::asCarbon($lastSent?->getAttribute('last_sent_at'))?->diffInDays(now()))
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function destinationEvidence(Location $location): array
    {
        $resolved = $this->linkResolver->resolveForLocation($location);
        $asset = ReviewRequestAsset::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('is_default')
            ->first();

        return [
            'review_link_available' => filled($resolved['url'] ?? null),
            'review_link_source' => $resolved['source'] ?? null,
            'review_link_is_direct' => (bool) ($resolved['is_direct_review_link'] ?? false),
            'qr_asset_id' => $asset?->id !== null ? (int) $asset->id : null,
        ];
    }

    /**
     * Defensible comparisons only: a gap is stated only against observed,
     * recurring competitor evidence.
     *
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $competitors
     * @return array<string, mixed>
     */
    private function gaps(array $profile, array $competitors): array
    {
        $ownerRating = $profile['rating'] !== null ? (float) $profile['rating'] : null;
        $ownerReviews = $profile['total_reviews'] !== null ? (int) $profile['total_reviews'] : null;
        $bestRating = $competitors['competitor_rating_best'] !== null ? (float) $competitors['competitor_rating_best'] : null;
        $medianReviews = $competitors['competitor_review_median'] !== null ? (int) $competitors['competitor_review_median'] : null;

        return [
            'rating_gap' => $ownerRating !== null && $bestRating !== null ? round($bestRating - $ownerRating, 2) : null,
            'review_count_ratio_vs_competitor_median' => $ownerReviews !== null && $medianReviews !== null && $medianReviews > 0
                ? round($ownerReviews / $medianReviews, 3)
                : null,
            'competitor_evidence_available' => $competitors['recurring_count'] > 0,
            'owner_profile_available' => $ownerRating !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function freshness(array $profile, array $reviews): array
    {
        $profileAt = $profile['synced_at'] !== null ? Carbon::parse((string) $profile['synced_at']) : null;
        $staleDays = (int) config('services.greplio.review_growth.manager.stale_profile_days', 45);
        $profileAgeDays = $profileAt !== null ? (int) $profileAt->diffInDays(now()) : null;

        return [
            'profile_age_days' => $profileAgeDays !== null ? (int) $profileAgeDays : null,
            'profile_stale' => $profileAgeDays !== null && (int) $profileAgeDays > $staleDays,
            'stale_after_days' => $staleDays,
            'review_history_rows' => (int) $reviews['history_rows'],
            'review_history_span_days' => $reviews['history_span_days'],
            'limitations' => array_values(array_filter([
                $profile['rating'] === null ? 'no_verified_profile_snapshot' : null,
                (int) $reviews['history_rows'] === 0 ? 'no_stored_review_rows' : null,
                $reviews['days_since_latest_review'] === null ? 'no_review_timestamps' : null,
            ])),
        ];
    }

    /**
     * @param  array<int, float|int>  $values
     */
    private function median(array $values): ?float
    {
        $values = array_values(array_map('floatval', $values));

        if ($values === []) {
            return null;
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 0
            ? round(($values[$middle - 1] + $values[$middle]) / 2, 2)
            : round($values[$middle], 2);
    }

    private static function asCarbon(mixed $value): ?Carbon
    {
        return match (true) {
            $value instanceof Carbon => $value,
            $value instanceof \DateTimeInterface => Carbon::instance($value),
            is_string($value) && $value !== '' => Carbon::parse($value),
            default => null,
        };
    }
}
