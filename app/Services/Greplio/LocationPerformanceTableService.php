<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoEventPostIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Services\Greplio\Reporting\QrScanMetricsService;
use App\Services\Greplio\Reporting\ReviewRequestMetricsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

class LocationPerformanceTableService
{
    /**
     * @var array<int, string>
     */
    private const PERIOD_KEYS = ['1d', '7d', '3m', '6m', '12m'];

    /**
     * @param  array<int, int>  $locationIds
     * @return array{status_line: string, cards: array<int, array<string, mixed>>}
     */
    public function build(int $tenantId, array $locationIds): array
    {
        $now = CarbonImmutable::now();
        $periods = $this->periodDefinitions($now);

        $locations = Location::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'tenant_id', 'city']);

        if ($locations->isEmpty()) {
            return [
                'status_line' => __('No locations yet. Add a location to see performance data.'),
                'cards' => [],
            ];
        }

        $snapshotsByLocation = $this->snapshotsByLocation($tenantId, $locationIds);
        $currentCounts = [
            'open_risk_alerts' => $this->openRiskAlertsByLocation($tenantId, $locationIds),
            'unanswered_reviews' => $this->unansweredReviewsByLocation($tenantId, $locationIds),
            'pending_reply_drafts' => $this->pendingReplyDraftsByLocation($tenantId, $locationIds),
            'pending_seo_drafts' => $this->pendingSeoDraftsByLocation($tenantId, $locationIds),
            'event_opportunities' => $this->eventOpportunitiesByLocation($tenantId, $locationIds),
        ];
        $tenant = Tenant::query()->whereKey($tenantId)->first();
        $qrMetrics = $tenant === null
            ? collect()
            : app(QrScanMetricsService::class)->batchLocationMetrics($tenant, $locationIds)->keyBy('location_id');
        $reviewRequestMetrics = $tenant === null
            ? collect()
            : app(ReviewRequestMetricsService::class)->batchLocationMetrics($tenant, $locationIds)->keyBy('location_id');

        $periodData = [];

        foreach ($periods as $period) {
            $start = $period['start'];
            $end = $now;
            $periodData[$period['key']] = [
                'review_counts' => $this->reviewCountsByLocation($tenantId, $locationIds, $start, $end),
                'star_counts' => $this->starCountsByLocation($tenantId, $locationIds, $start, $end),
                'reported_1star' => $this->reported1StarByLocation($tenantId, $locationIds, $start, $end),
                'new_risk_alerts' => $this->riskAlertsByLocation($tenantId, $locationIds, $start, $end),
                'new_reply_drafts' => $this->replyDraftsByLocation($tenantId, $locationIds, $start, $end),
                'new_reportable_reviews' => $this->reportableReviewsByLocation($tenantId, $locationIds, $start, $end),
                'new_staff_tasks' => $this->staffTasksByLocation($tenantId, $locationIds, $start, $end),
                'notifications_sent' => $this->notificationsSentByLocation($tenantId, $locationIds, $start, $end),
                'new_qr_assets' => $this->qrAssetsByLocation($tenantId, $locationIds, $start, $end),
                'qr_scans' => $this->qrScansByLocation($tenantId, $locationIds, $start, $end),
                'invitations_sent' => $this->invitationsSentByLocation($tenantId, $locationIds, $start, $end),
                'new_seo_suggestions' => $this->seoSuggestionsByLocation($tenantId, $locationIds, $start, $end),
                'new_event_post_ideas' => $this->eventPostIdeasByLocation($tenantId, $locationIds, $start, $end),
                'posts_posted' => $this->postsPostedByLocation($tenantId, $locationIds, $start, $end),
            ];
        }

        $cards = $locations
            ->map(fn (Location $location): array => $this->locationCard(
                $location,
                $snapshotsByLocation->get($location->id, collect()),
                $currentCounts,
                $periodData,
                $periods,
                $qrMetrics,
                $reviewRequestMetrics,
            ))
            ->values()
            ->all();

        $rollup = $this->rollupCard(
            $snapshotsByLocation,
            $currentCounts,
            $periodData,
            $periods,
            $qrMetrics,
            $reviewRequestMetrics,
        );
        array_unshift($cards, $rollup);

        return [
            'status_line' => $this->monitoringStatusLine($locations, $snapshotsByLocation),
            'cards' => $cards,
        ];
    }

    /**
     * @return array<int, array{key: string, label: string, start: CarbonImmutable}>
     */
    public function periodDefinitions(CarbonImmutable $now): array
    {
        return array_map(
            fn (string $period): array => [
                'key' => $period,
                'label' => $this->periodLabel($period),
                'start' => $this->resolvePeriodStart($now, $period),
            ],
            self::PERIOD_KEYS,
        );
    }

    public function resolvePeriodStart(CarbonImmutable $now, string $period): CarbonImmutable
    {
        return match ($period) {
            '1d' => $now->subDay(),
            '3m' => $now->subMonths(3),
            '6m' => $now->subMonths(6),
            '12m' => $now->subYear(),
            default => $now->subDays(7),
        };
    }

    /**
     * Step 24A — bounded executive facts for the at-a-glance home dashboard.
     *
     * Reuses the same canonical snapshot/review math as build() without
     * loading the multi-period matrix or the per-location detail metrics, so
     * the home dashboard does not execute the heavy analytics queries.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function executiveSummary(int $tenantId, array $locationIds, CarbonImmutable $periodStart, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();

        $locations = Location::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $locationIds)
            // Step 24A.2.1 — archived locations are excluded from dashboard
            // intelligence (inactive/closed-but-monitored locations stay).
            ->where('status', '!=', LocationStatus::ARCHIVED)
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'tenant_id', 'city']);

        if ($locations->isEmpty()) {
            return [
                'status_line' => __('No locations yet. Add a location to see performance data.'),
                'locations' => [],
                'locations_count' => 0,
                'monitored_count' => 0,
                'rating' => null,
                'previous_rating' => null,
                'rating_change' => null,
                'total_reviews' => null,
                'reviews_in_period' => 0,
                'low_star_in_period' => 0,
                'star_counts' => $this->emptyStarCounts(),
                'current_star_counts' => $this->emptyStarCounts(),
                'start_total_reviews' => null,
                'review_growth_absolute' => null,
                'review_growth_percent' => null,
                'last_profile_sync_at' => null,
                'current_distribution_locations' => 0,
            ];
        }

        $snapshotsByLocation = $this->snapshotsByLocation($tenantId, $locationIds);
        $currentCounts = [
            'open_risk_alerts' => $this->openRiskAlertsByLocation($tenantId, $locationIds),
            'unanswered_reviews' => $this->unansweredReviewsByLocation($tenantId, $locationIds),
            'pending_reply_drafts' => $this->pendingReplyDraftsByLocation($tenantId, $locationIds),
        ];
        $reviewCounts = $this->reviewCountsByLocation($tenantId, $locationIds, $periodStart, $now);
        $starCounts = $this->starCountsByLocation($tenantId, $locationIds, $periodStart, $now);
        $repliesPrepared = $this->replyDraftsPreparedByLocation($tenantId, $locationIds, $periodStart, $now);
        $postsPrepared = $this->googlePostsPreparedByLocation($tenantId, $locationIds, $periodStart, $now);
        $postsPublished = $this->googlePostsPublishedByLocation($tenantId, $locationIds, $periodStart, $now);

        $latestSnapshots = $snapshotsByLocation
            ->map(fn (Collection $snapshots): ?BusinessProfileSnapshot => $snapshots->first())
            ->filter()
            ->values();

        $previousSnapshots = $this->previousSnapshotsForPeriod($snapshotsByLocation, $periodStart);
        $currentRating = $this->weightedRating($latestSnapshots);
        $previousRating = $this->weightedRating($previousSnapshots);
        $periodStarCounts = $this->sumStarCounts($starCounts);
        $currentStarCounts = $this->sumStarCounts(
            $latestSnapshots->mapWithKeys(fn (BusinessProfileSnapshot $snapshot): array => [
                $snapshot->location_id => $this->starCountsFromDistribution($snapshot->rating_distribution),
            ])->all(),
        );
        $endTotalReviews = $latestSnapshots->isEmpty()
            ? null
            : (int) $latestSnapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count);
        $startTotalReviews = $previousSnapshots->isEmpty()
            ? null
            : (int) $previousSnapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count);
        $currentDistributionLocations = $latestSnapshots
            ->filter(fn (BusinessProfileSnapshot $snapshot): bool => array_sum($this->starCountsFromDistribution($snapshot->rating_distribution)) > 0)
            ->count();

        $rows = $locations->map(function (Location $location) use ($snapshotsByLocation, $previousSnapshots, $currentCounts, $reviewCounts, $starCounts, $repliesPrepared, $postsPrepared, $postsPublished): array {
            $locationId = $location->id;
            $latest = $snapshotsByLocation->get($locationId, collect())->first();
            $previous = $previousSnapshots->get($locationId);
            $locationStars = $starCounts[$locationId] ?? $this->emptyStarCounts();
            $locationCurrentStars = $this->starCountsFromDistribution($latest?->rating_distribution);

            return [
                'location_id' => $locationId,
                'location_uuid' => $location->uuid,
                'location_name' => $location->name,
                'city' => $location->city,
                'current_rating' => $latest?->rating,
                'previous_rating' => $previous?->rating,
                'rating_change' => $this->ratingChange($latest?->rating, $previous?->rating),
                'total_reviews' => $latest?->review_count,
                'start_total_reviews' => $previous?->review_count,
                'review_growth_absolute' => $latest?->review_count === null || $previous?->review_count === null
                    ? null
                    : (int) $latest->review_count - (int) $previous->review_count,
                'review_growth_percent' => $this->reviewGrowthPercent(
                    $latest?->review_count === null || $previous?->review_count === null ? null : (int) $latest->review_count - (int) $previous->review_count,
                    $previous?->review_count === null ? null : (int) $previous->review_count,
                ),
                'last_profile_sync_at' => $latest?->synced_at,
                'reviews_in_period' => (int) ($reviewCounts[$locationId] ?? 0),
                'low_star_in_period' => $this->lowStarCount($locationStars),
                'star_counts' => $locationCurrentStars,
                'period_star_counts' => $locationStars,
                'unanswered_reviews' => (int) ($currentCounts['unanswered_reviews'][$locationId] ?? 0),
                'pending_reply_drafts' => (int) ($currentCounts['pending_reply_drafts'][$locationId] ?? 0),
                'open_risk_alerts' => (int) ($currentCounts['open_risk_alerts'][$locationId] ?? 0),
                'replies_prepared' => (int) ($repliesPrepared[$locationId] ?? 0),
                'posts_prepared' => (int) ($postsPrepared[$locationId] ?? 0),
                'posts_published' => (int) ($postsPublished[$locationId] ?? 0),
            ];
        })->values()->all();

        return [
            'status_line' => $this->monitoringStatusLine($locations, $snapshotsByLocation),
            'locations' => $rows,
            'locations_count' => $locations->count(),
            'monitored_count' => $snapshotsByLocation->count(),
            'rating' => $currentRating,
            'previous_rating' => $previousRating,
            'rating_change' => $this->ratingChange($currentRating, $previousRating),
            'total_reviews' => $endTotalReviews,
            'start_total_reviews' => $startTotalReviews,
            'review_growth_absolute' => $endTotalReviews === null || $startTotalReviews === null
                ? null
                : $endTotalReviews - $startTotalReviews,
            'review_growth_percent' => $this->reviewGrowthPercent(
                $endTotalReviews === null || $startTotalReviews === null ? null : $endTotalReviews - $startTotalReviews,
                $startTotalReviews,
            ),
            'reviews_in_period' => $this->sumCountMap($reviewCounts),
            'low_star_in_period' => $this->lowStarCount($periodStarCounts),
            'star_counts' => $periodStarCounts,
            'current_star_counts' => $currentStarCounts,
            'current_distribution_total' => array_sum($currentStarCounts),
            'current_distribution_locations' => $currentDistributionLocations,
            'last_profile_sync_at' => $latestSnapshots->max('synced_at'),
        ];
    }

    /**
     * Canonical owner star distribution for one snapshot (1★…5★ counts).
     *
     * @return array<int, int>
     */
    private function starCountsFromDistribution(mixed $distribution): array
    {
        $counts = $this->emptyStarCounts();

        if (! is_array($distribution)) {
            return $counts;
        }

        foreach (range(1, 5) as $star) {
            $counts[$star] = max(0, (int) ($distribution[$star] ?? $distribution[(string) $star] ?? 0));
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function replyDraftsPreparedByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->countByLocation(
            ReviewReplyDraft::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function googlePostsPreparedByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->countByLocation(
            LocationSeoSuggestion::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('suggestion_type', 'google_post')
                ->whereNotNull('publish_status')
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function googlePostsPublishedByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->countByLocation(
            LocationSeoSuggestion::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('publish_status', 'published')
                ->whereNotNull('provider_confirmed_at')
                ->where('provider_confirmed_at', '>=', $start)
                ->where('provider_confirmed_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, Collection<int, BusinessProfileSnapshot>>
     */
    private function snapshotsByLocation(int $tenantId, array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->get(['id', 'location_id', 'rating', 'review_count', 'rating_distribution', 'synced_at'])
            ->groupBy('location_id');
    }

    /**
     * @param  array<string, array<int, int>>  $currentCounts
     * @param  array<string, array<string, mixed>>  $periodData
     * @param  array<int, array{key: string, label: string, start: CarbonImmutable}>  $periods
     * @param  Collection<int, array<string, mixed>>  $qrMetrics
     * @param  Collection<int, array<string, mixed>>  $reviewRequestMetrics
     * @return array<string, mixed>
     */
    private function locationCard(
        Location $location,
        Collection $locationSnapshots,
        array $currentCounts,
        array $periodData,
        array $periods,
        Collection $qrMetrics,
        Collection $reviewRequestMetrics,
    ): array {
        $latestSnapshot = $locationSnapshots->first();
        $locationId = $location->id;

        $metrics = [];

        foreach ($periods as $period) {
            $key = $period['key'];
            $start = $period['start'];
            $previousSnapshot = $locationSnapshots
                ->first(fn (BusinessProfileSnapshot $snapshot): bool => $snapshot->synced_at !== null && $snapshot->synced_at->lt($start));
            $reviewsGained = (int) ($periodData[$key]['review_counts'][$locationId] ?? 0);
            $ratingChange = $this->ratingChange($latestSnapshot?->rating, $previousSnapshot?->rating);
            $ratingChangePercent = $this->ratingChangePercent($ratingChange, $previousSnapshot?->rating);
            $reviewGrowthPercent = $this->reviewGrowthPercent($reviewsGained, $previousSnapshot?->review_count);

            $metrics[$key] = [
                'rating' => $previousSnapshot?->rating,
                'rating_change' => $ratingChange,
                'rating_change_percent' => $ratingChangePercent,
                'reviews_gained' => $reviewsGained,
                'review_growth_percent' => $reviewGrowthPercent,
                'star_counts' => $periodData[$key]['star_counts'][$locationId] ?? $this->emptyStarCounts(),
                'reported_1star' => (int) ($periodData[$key]['reported_1star'][$locationId] ?? 0),
                'new_risk_alerts' => (int) ($periodData[$key]['new_risk_alerts'][$locationId] ?? 0),
                'new_reply_drafts' => (int) ($periodData[$key]['new_reply_drafts'][$locationId] ?? 0),
                'new_reportable_reviews' => (int) ($periodData[$key]['new_reportable_reviews'][$locationId] ?? 0),
                'new_staff_tasks' => (int) ($periodData[$key]['new_staff_tasks'][$locationId] ?? 0),
                'notifications_sent' => (int) ($periodData[$key]['notifications_sent'][$locationId] ?? 0),
                'new_qr_assets' => (int) ($periodData[$key]['new_qr_assets'][$locationId] ?? 0),
                'qr_scans' => (int) ($periodData[$key]['qr_scans'][$locationId] ?? 0),
                'invitations_sent' => (int) ($periodData[$key]['invitations_sent'][$locationId] ?? 0),
                'new_seo_suggestions' => (int) ($periodData[$key]['new_seo_suggestions'][$locationId] ?? 0),
                'new_event_post_ideas' => (int) ($periodData[$key]['new_event_post_ideas'][$locationId] ?? 0),
                'posts_posted' => (int) ($periodData[$key]['posts_posted'][$locationId] ?? 0),
            ];
        }

        $sevenDayMetric = $metrics['7d'];

        return [
            'location_id' => $locationId,
            'location_uuid' => $location->uuid,
            'location_name' => $location->name,
            'city' => $location->city,
            'current_rating' => $latestSnapshot?->rating,
            'total_reviews' => $latestSnapshot?->review_count,
            'open_risk_alerts' => (int) ($currentCounts['open_risk_alerts'][$locationId] ?? 0),
            'unanswered_reviews' => (int) ($currentCounts['unanswered_reviews'][$locationId] ?? 0),
            'pending_reply_drafts' => (int) ($currentCounts['pending_reply_drafts'][$locationId] ?? 0),
            'pending_seo_drafts' => (int) ($currentCounts['pending_seo_drafts'][$locationId] ?? 0),
            'reviews_last_7d' => (int) ($sevenDayMetric['reviews_gained'] ?? 0),
            'low_star_last_7d' => $this->lowStarCount($sevenDayMetric['star_counts'] ?? []),
            'seo_event_count' => (int) ($currentCounts['pending_seo_drafts'][$locationId] ?? 0)
                + (int) ($currentCounts['event_opportunities'][$locationId] ?? 0),
            'qr_total_scans' => (int) ($qrMetrics->get($locationId)['qr_total_scans'] ?? 0),
            'invites_sent' => (int) ($reviewRequestMetrics->get($locationId)['review_requests_total_sent'] ?? 0),
            'posts_posted' => null,
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  Collection<int, Collection<int, BusinessProfileSnapshot>>  $snapshotsByLocation
     * @param  array<string, array<int, int>>  $currentCounts
     * @param  array<string, array<string, mixed>>  $periodData
     * @param  array<int, array{key: string, label: string, start: CarbonImmutable}>  $periods
     * @param  Collection<int, array<string, mixed>>  $qrMetrics
     * @param  Collection<int, array<string, mixed>>  $reviewRequestMetrics
     * @return array<string, mixed>
     */
    private function rollupCard(
        Collection $snapshotsByLocation,
        array $currentCounts,
        array $periodData,
        array $periods,
        Collection $qrMetrics,
        Collection $reviewRequestMetrics,
    ): array {
        $latestSnapshots = $snapshotsByLocation
            ->map(fn (Collection $snapshots): ?BusinessProfileSnapshot => $snapshots->first())
            ->filter()
            ->values();

        $metrics = [];

        foreach ($periods as $period) {
            $key = $period['key'];
            $start = $period['start'];
            $previousSnapshots = $this->previousSnapshotsForPeriod($snapshotsByLocation, $start);
            $previousLocationIds = $previousSnapshots->pluck('location_id')->all();
            $currentSnapshotsForComparison = $latestSnapshots
                ->filter(fn (BusinessProfileSnapshot $snapshot): bool => in_array($snapshot->location_id, $previousLocationIds, true))
                ->values();
            $currentRating = $this->weightedRating($currentSnapshotsForComparison);
            $previousRating = $this->weightedRating($previousSnapshots);
            $ratingChange = $this->ratingChange($currentRating, $previousRating);
            $reviewsGained = $this->sumCountMap($periodData[$key]['review_counts']);
            $reviewsGainedForGrowth = 0;

            foreach ($previousLocationIds as $locationId) {
                $reviewsGainedForGrowth += (int) ($periodData[$key]['review_counts'][$locationId] ?? 0);
            }

            $ratingChangePercent = $this->ratingChangePercent($ratingChange, $previousRating);
            $reviewGrowthPercent = $this->reviewGrowthPercent(
                $reviewsGainedForGrowth,
                (int) $previousSnapshots->sum('review_count'),
            );

            $metrics[$key] = [
                'rating' => $previousRating,
                'rating_change' => $ratingChange,
                'rating_change_percent' => $ratingChangePercent,
                'reviews_gained' => $reviewsGained,
                'review_growth_percent' => $reviewGrowthPercent,
                'star_counts' => $this->sumStarCounts($periodData[$key]['star_counts']),
                'reported_1star' => $this->sumCountMap($periodData[$key]['reported_1star']),
                'new_risk_alerts' => $this->sumCountMap($periodData[$key]['new_risk_alerts']),
                'new_reply_drafts' => $this->sumCountMap($periodData[$key]['new_reply_drafts']),
                'new_reportable_reviews' => $this->sumCountMap($periodData[$key]['new_reportable_reviews']),
                'new_staff_tasks' => $this->sumCountMap($periodData[$key]['new_staff_tasks']),
                'notifications_sent' => $this->sumCountMap($periodData[$key]['notifications_sent']),
                'new_qr_assets' => $this->sumCountMap($periodData[$key]['new_qr_assets']),
                'qr_scans' => $this->sumCountMap($periodData[$key]['qr_scans']),
                'invitations_sent' => $this->sumCountMap($periodData[$key]['invitations_sent']),
                'new_seo_suggestions' => $this->sumCountMap($periodData[$key]['new_seo_suggestions']),
                'new_event_post_ideas' => $this->sumCountMap($periodData[$key]['new_event_post_ideas']),
                'posts_posted' => $this->sumCountMap($periodData[$key]['posts_posted']),
            ];
        }

        $sevenDayMetric = $metrics['7d'];

        return [
            'location_id' => null,
            'location_uuid' => null,
            'location_name' => __('All locations'),
            'city' => null,
            'current_rating' => $this->weightedRating($latestSnapshots),
            'total_reviews' => $latestSnapshots->isEmpty()
                ? null
                : $latestSnapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count),
            'open_risk_alerts' => $this->sumCountMap($currentCounts['open_risk_alerts']),
            'unanswered_reviews' => $this->sumCountMap($currentCounts['unanswered_reviews']),
            'pending_reply_drafts' => $this->sumCountMap($currentCounts['pending_reply_drafts']),
            'pending_seo_drafts' => $this->sumCountMap($currentCounts['pending_seo_drafts']),
            'reviews_last_7d' => (int) ($sevenDayMetric['reviews_gained'] ?? 0),
            'low_star_last_7d' => $this->lowStarCount($sevenDayMetric['star_counts'] ?? []),
            'seo_event_count' => $this->sumCountMap($currentCounts['pending_seo_drafts'])
                + $this->sumCountMap($currentCounts['event_opportunities']),
            'qr_total_scans' => (int) $qrMetrics->sum('qr_total_scans'),
            'invites_sent' => (int) $reviewRequestMetrics->sum('review_requests_total_sent'),
            'posts_posted' => null,
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  Collection<int, Collection<int, BusinessProfileSnapshot>>  $snapshotsByLocation
     * @return Collection<int, BusinessProfileSnapshot>
     */
    private function previousSnapshotsForPeriod(Collection $snapshotsByLocation, CarbonImmutable $start): Collection
    {
        return $snapshotsByLocation
            ->map(fn (Collection $snapshots): ?BusinessProfileSnapshot => $snapshots
                ->first(fn (BusinessProfileSnapshot $snapshot): bool => $snapshot->synced_at !== null && $snapshot->synced_at->lt($start)))
            ->filter()
            ->keyBy('location_id');
    }

    /**
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     */
    private function weightedRating(Collection $snapshots): ?float
    {
        $reviewCount = $snapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count);

        if ($snapshots->isEmpty() || $reviewCount === 0) {
            return null;
        }

        $weightedRating = $snapshots->sum(
            fn (BusinessProfileSnapshot $snapshot): float => (float) ($snapshot->rating ?? 0) * (int) $snapshot->review_count,
        );

        return round($weightedRating / $reviewCount, 2);
    }

    private function ratingChange(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null) {
            return null;
        }

        return round($current - $previous, 2);
    }

    private function ratingChangePercent(?float $ratingChange, ?float $previous): ?float
    {
        if ($ratingChange === null || $previous === null || $previous == 0.0) {
            return null;
        }

        return round(($ratingChange / $previous) * 100, 1);
    }

    private function reviewGrowthPercent(?int $reviewsGained, ?int $previousTotal): ?float
    {
        if ($reviewsGained === null || $previousTotal === null || $previousTotal === 0) {
            return null;
        }

        return round(($reviewsGained / $previousTotal) * 100, 1);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function reviewCountsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('location_id, COUNT(*) as cnt')
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<int, int>>
     */
    private function starCountsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        $counts = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('location_id, rating, COUNT(*) as cnt')
            ->groupBy('location_id', 'rating')
            ->get();

        $result = [];

        foreach ($locationIds as $locationId) {
            $result[$locationId] = $this->emptyStarCounts();
        }

        foreach ($counts as $count) {
            $result[$count->location_id][(int) $count->rating] = (int) $count->cnt;
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function reported1StarByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('rating', 1)
            ->where('manually_reported_at', '>=', $start)
            ->where('manually_reported_at', '<', $end)
            ->selectRaw('location_id, COUNT(*) as cnt')
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function riskAlertsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            ReviewRiskAlert::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereNotNull('detected_at')
                ->where('detected_at', '>=', $start)
                ->where('detected_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function replyDraftsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            ReviewReplyDraft::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function reportableReviewsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            ReviewReportabilityAnalysis::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', [
                    ReviewReportabilityStatus::LIKELY_REPORTABLE,
                    ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                    ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
                ])
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function staffTasksByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            ReputationTask::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function notificationsSentByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return AlertNotificationDelivery::query()
            ->selectRaw('greplio_alerts.location_id as location_id, COUNT(alert_notification_deliveries.id) as cnt')
            ->join('greplio_alerts', 'greplio_alerts.id', '=', 'alert_notification_deliveries.greplio_alert_id')
            ->where('alert_notification_deliveries.tenant_id', $tenantId)
            ->where('alert_notification_deliveries.status', AlertNotificationDeliveryStatus::SENT)
            ->whereIn('greplio_alerts.location_id', $locationIds)
            ->whereNotNull('alert_notification_deliveries.sent_at')
            ->where('alert_notification_deliveries.sent_at', '>=', $start)
            ->where('alert_notification_deliveries.sent_at', '<', $end)
            ->groupBy('greplio_alerts.location_id')
            ->pluck('cnt', 'location_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function qrAssetsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            ReviewRequestAsset::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function qrScansByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        $counts = $this->countByLocation(
            ReviewRequestAssetScanEvent::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('scanned_at', '>=', $start)
                ->where('scanned_at', '<', $end),
        );

        $eventTable = (new ReviewRequestAssetScanEvent)->getTable();
        $assetTable = (new ReviewRequestAsset)->getTable();

        $legacyCounts = $this->countByLocation(
            ReviewRequestAsset::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('scan_count', 1)
                ->whereNotNull('last_scanned_at')
                ->where('last_scanned_at', '>=', $start)
                ->where('last_scanned_at', '<', $end)
                ->whereNotExists(function (QueryBuilder $query) use ($eventTable, $assetTable): QueryBuilder {
                    return $query
                        ->selectRaw('1')
                        ->from($eventTable)
                        ->whereColumn($eventTable.'.review_request_asset_id', $assetTable.'.id');
                }),
        );

        foreach ($legacyCounts as $locationId => $count) {
            $counts[$locationId] = ($counts[$locationId] ?? 0) + $count;
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function seoSuggestionsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            LocationSeoSuggestion::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function eventPostIdeasByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            LocationSeoEventPostIdea::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereNotNull('generated_at')
                ->where('generated_at', '>=', $start)
                ->where('generated_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function invitationsSentByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            ReviewRequestCampaignRecipient::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereNotNull('sent_at')
                ->where('sent_at', '>=', $start)
                ->where('sent_at', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function postsPostedByLocation(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            LocationBusinessPost::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereNotNull('post_date')
                ->where('post_date', '>=', $start)
                ->where('post_date', '<', $end),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function openRiskAlertsByLocation(int $tenantId, array $locationIds): array
    {
        return $this->countByLocation(
            ReviewRiskAlert::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('status', ReviewRiskAlertStatus::OPEN),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function unansweredReviewsByLocation(int $tenantId, array $locationIds): array
    {
        return $this->countByLocation(
            Review::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('is_answered', false),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function pendingReplyDraftsByLocation(int $tenantId, array $locationIds): array
    {
        return $this->countByLocation(
            ReviewReplyDraft::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL]),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function pendingSeoDraftsByLocation(int $tenantId, array $locationIds): array
    {
        return $this->countByLocation(
            LocationSeoSuggestion::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', ['suggested', 'accepted', 'planned']),
        );
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function eventOpportunitiesByLocation(int $tenantId, array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->countByLocation(
            LocationSeoEventOpportunity::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', ['discovered', 'suggested'])
                ->where(fn (Builder $query): Builder => $query
                    ->whereNull('event_date')
                    ->orWhereDate('event_date', '>=', now()->toDateString())),
        );
    }

    /**
     * @return array<int, int>
     */
    private function countByLocation(Builder $query): array
    {
        return $query
            ->selectRaw('location_id, COUNT(*) as cnt')
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function emptyStarCounts(): array
    {
        return [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
    }

    /**
     * @param  array<int, int>  $counts
     */
    private function sumCountMap(array $counts): int
    {
        return (int) array_sum($counts);
    }

    /**
     * @param  array<int, int>  $starCounts
     */
    private function lowStarCount(array $starCounts): int
    {
        return (int) ($starCounts[1] ?? 0) + (int) ($starCounts[2] ?? 0);
    }

    /**
     * @param  array<int, array<int, int>>  $starCountsByLocation
     * @return array<int, int>
     */
    private function sumStarCounts(array $starCountsByLocation): array
    {
        $result = $this->emptyStarCounts();

        foreach ($starCountsByLocation as $counts) {
            foreach ($result as $star => $_) {
                $result[$star] += (int) ($counts[$star] ?? 0);
            }
        }

        return $result;
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, Collection<int, BusinessProfileSnapshot>>  $snapshotsByLocation
     */
    private function monitoringStatusLine(Collection $locations, Collection $snapshotsByLocation): string
    {
        $total = $locations->count();
        $withData = $snapshotsByLocation->count();
        $waiting = $total - $withData;

        if ($withData === 0) {
            return __('Monitoring: waiting for Google profile data for :count locations.', ['count' => $total]);
        }

        if ($waiting === 0) {
            return __('Monitoring: :count of :total locations have current Google profile data.', [
                'count' => $withData,
                'total' => $total,
            ]);
        }

        return __('Monitoring: :with of :total locations have current Google profile data; :waiting waiting.', [
            'with' => $withData,
            'total' => $total,
            'waiting' => $waiting,
        ]);
    }

    private function periodLabel(string $period): string
    {
        return match ($period) {
            '1d' => __('1 day'),
            '3m' => __('3 months'),
            '6m' => __('6 months'),
            '12m' => __('12 months'),
            default => __('7 days'),
        };
    }
}
