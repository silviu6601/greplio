<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 6A — deterministic Review Growth Manager decision service.
 *
 * Answers: does this location need review-growth attention, why, and what
 * can Greplio safely prepare? Signals come from stored review history and
 * request infrastructure only; no metric is fabricated. At most ONE growth
 * priority location per tenant. Review requests are always neutral and
 * never gated by sentiment/rating.
 */
class ReviewGrowthManagerDecisionService
{
    public const STATE_LOW_REVIEW_VELOCITY = 'low_review_velocity';

    public const STATE_LONG_TIME_SINCE_LAST_REVIEW = 'long_time_since_last_review';

    public const STATE_CONSISTENT = 'review_growth_consistent';

    public const STATE_CAMPAIGN_ACTIVE = 'campaign_already_active';

    public const STATE_INSUFFICIENT_DATA = 'insufficient_data';

    public const STATE_NO_ACTION = 'no_action_needed';

    public const ACTION_PREPARE_CAMPAIGN = 'prepare_review_request_campaign';

    public const ACTION_USE_QR = 'use_existing_qr_asset';

    public const ACTION_REMIND_STAFF = 'remind_staff_to_request_reviews';

    public const ACTION_MONITOR = 'monitor';

    public const ACTION_NO_ACTION = 'no_action';

    /**
     * @return array<string, mixed>
     */
    public function decisionFor(Location $location): array
    {
        $signals = $this->signals($location);
        $campaign = $this->activeCampaign($location);
        $qr = $this->qrAsset($location);

        if ($signals['has_any_reviews'] === false || $signals['rating'] === null) {
            $state = self::STATE_INSUFFICIENT_DATA;
            $action = self::ACTION_NO_ACTION;
        } elseif ($campaign !== null) {
            $state = self::STATE_CAMPAIGN_ACTIVE;
            $action = self::ACTION_MONITOR;
        } elseif ($signals['days_since_latest_review'] !== null && $signals['days_since_latest_review'] >= 30 && $signals['reviews_last_30d'] === 0) {
            $state = self::STATE_LONG_TIME_SINCE_LAST_REVIEW;
            $action = self::ACTION_PREPARE_CAMPAIGN;
        } elseif ($signals['reviews_last_30d'] < (int) config('services.greplio.review_growth.low_velocity_threshold', 5)) {
            $state = self::STATE_LOW_REVIEW_VELOCITY;
            $action = self::ACTION_PREPARE_CAMPAIGN;
        } elseif ($signals['reviews_last_30d'] >= (int) config('services.greplio.review_growth.low_velocity_threshold', 5)
            && ($signals['previous_30d'] === 0 || $signals['reviews_last_30d'] >= (int) ($signals['previous_30d'] * 0.5))) {
            $state = self::STATE_CONSISTENT;
            $action = self::ACTION_MONITOR;
        } else {
            $state = self::STATE_NO_ACTION;
            $action = self::ACTION_NO_ACTION;
        }

        if ($qr !== null && $action === self::ACTION_PREPARE_CAMPAIGN) {
            $action = self::ACTION_USE_QR;
        }

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'state' => $state,
            'reason' => $state,
            'action_type' => $action,
            'signals' => $signals,
            'campaign' => $campaign === null ? null : [
                'id' => (int) $campaign->id,
                'status' => (string) $campaign->status,
            ],
            'qr_asset' => $qr === null ? null : ['id' => (int) $qr->id],
            'priority' => $this->statePriority($state),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function decisionsForLocations(Tenant $tenant, array $locationIds): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->get();

        return $locations
            ->map(fn (Location $location): array => $this->decisionFor($location))
            ->values();
    }

    /**
     * One growth priority per tenant (deterministic; lower priority int
     * wins, then fewer recent reviews, then location id).
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>|null
     */
    public function priorityDecision(Tenant $tenant, array $locationIds): ?array
    {
        return $this->decisionsForLocations($tenant, $locationIds)
            ->filter(fn (array $row): bool => in_array($row['action_type'], [
                self::ACTION_PREPARE_CAMPAIGN,
                self::ACTION_USE_QR,
                self::ACTION_REMIND_STAFF,
            ], true))
            ->sortBy([
                fn (array $row): int => $row['priority'],
                fn (array $row): int => $row['signals']['reviews_last_30d'],
                fn (array $row): int => $row['location_id'],
            ])
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function signals(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $reviewsLast7d = $this->reviewCount($location, now()->subDays(7), null);
        $reviewsLast30d = $this->reviewCount($location, now()->subDays(30), null);
        $previous30d = $this->reviewCount($location, now()->subDays(60), now()->subDays(30));
        $latest = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('reviewed_at')
            ->first();

        $daysSince = $latest?->reviewed_at !== null
            ? max(0, (int) Carbon::parse($latest->reviewed_at)->diffInDays(now(), false))
            : null;

        return [
            'rating' => $snapshot?->rating,
            'total_reviews' => $snapshot?->review_count,
            'reviews_last_7d' => $reviewsLast7d,
            'reviews_last_30d' => $reviewsLast30d,
            'previous_30d' => $previous30d,
            'days_since_latest_review' => $daysSince,
            'has_any_reviews' => Review::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->exists(),
        ];
    }

    private function reviewCount(Location $location, Carbon $from, ?Carbon $to): int
    {
        $query = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('reviewed_at', '>=', $from);

        if ($to !== null) {
            $query->where('reviewed_at', '<', $to);
        }

        return $query->count();
    }

    private function activeCampaign(Location $location): ?ReviewRequestCampaign
    {
        return ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', ['draft', 'ready', 'scheduled', 'sending'])
            ->latest('id')
            ->first();
    }

    private function qrAsset(Location $location): ?ReviewRequestAsset
    {
        return ReviewRequestAsset::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('id')
            ->first();
    }

    private function statePriority(string $state): int
    {
        return match ($state) {
            self::STATE_LONG_TIME_SINCE_LAST_REVIEW => 1,
            self::STATE_LOW_REVIEW_VELOCITY => 2,
            self::STATE_CAMPAIGN_ACTIVE => 3,
            self::STATE_CONSISTENT => 4,
            default => 9,
        };
    }
}
