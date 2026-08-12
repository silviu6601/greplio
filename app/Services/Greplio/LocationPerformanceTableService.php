<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
        ];

        $periodData = [];

        foreach ($periods as $period) {
            $start = $period['start'];
            $periodData[$period['key']] = [
                'review_counts' => $this->reviewCountsByLocation($tenantId, $locationIds, $start),
                'star_counts' => $this->starCountsByLocation($tenantId, $locationIds, $start),
                'reported_1star' => $this->reported1StarByLocation($tenantId, $locationIds, $start),
            ];
        }

        $cards = $locations
            ->map(fn (Location $location): array => $this->locationCard(
                $location,
                $snapshotsByLocation->get($location->id, collect()),
                $currentCounts,
                $periodData,
                $periods,
            ))
            ->values()
            ->all();

        $rollup = $this->rollupCard($snapshotsByLocation, $currentCounts, $periodData, $periods);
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
            '1d' => $now->subDay()->startOfDay(),
            '3m' => $now->subMonths(3)->startOfDay(),
            '6m' => $now->subMonths(6)->startOfDay(),
            '12m' => $now->subYear()->startOfDay(),
            default => $now->subDays(7)->startOfDay(),
        };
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
            ->get(['id', 'location_id', 'rating', 'review_count', 'synced_at'])
            ->groupBy('location_id');
    }

    /**
     * @param  array<string, array<int, int>>  $currentCounts
     * @param  array<string, array<string, mixed>>  $periodData
     * @param  array<int, array{key: string, label: string, start: CarbonImmutable}>  $periods
     * @return array<string, mixed>
     */
    private function locationCard(
        Location $location,
        Collection $locationSnapshots,
        array $currentCounts,
        array $periodData,
        array $periods,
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
            $growth = $this->reviewGrowthPercent($reviewsGained, $previousSnapshot?->review_count);

            $metrics[$key] = [
                'rating_change' => $ratingChange,
                'rating_change_percent' => $ratingChangePercent,
                'reviews_gained' => $reviewsGained,
                'review_growth_percent' => $growth['percent'],
                'review_growth_is_new' => $growth['is_new'],
                'star_counts' => $periodData[$key]['star_counts'][$locationId] ?? $this->emptyStarCounts(),
                'reported_1star' => (int) ($periodData[$key]['reported_1star'][$locationId] ?? 0),
                'qr_scans' => null,
                'invitations_sent' => null,
                'failed_invitations' => null,
                'posts_posted' => null,
            ];
        }

        return [
            'location_id' => $locationId,
            'location_uuid' => $location->uuid,
            'location_name' => $location->name,
            'city' => $location->city,
            'current_rating' => $latestSnapshot?->rating,
            'total_reviews' => (int) ($latestSnapshot?->review_count ?? 0),
            'open_risk_alerts' => (int) ($currentCounts['open_risk_alerts'][$locationId] ?? 0),
            'unanswered_reviews' => (int) ($currentCounts['unanswered_reviews'][$locationId] ?? 0),
            'pending_reply_drafts' => (int) ($currentCounts['pending_reply_drafts'][$locationId] ?? 0),
            'pending_seo_drafts' => (int) ($currentCounts['pending_seo_drafts'][$locationId] ?? 0),
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  Collection<int, Collection<int, BusinessProfileSnapshot>>  $snapshotsByLocation
     * @param  array<string, array<int, int>>  $currentCounts
     * @param  array<string, array<string, mixed>>  $periodData
     * @param  array<int, array{key: string, label: string, start: CarbonImmutable}>  $periods
     * @return array<string, mixed>
     */
    private function rollupCard(
        Collection $snapshotsByLocation,
        array $currentCounts,
        array $periodData,
        array $periods,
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
            $growth = $this->reviewGrowthPercent($reviewsGained, $previousSnapshots->sum('review_count'));

            $metrics[$key] = [
                'rating_change' => $ratingChange,
                'rating_change_percent' => $this->ratingChangePercent($ratingChange, $previousRating),
                'reviews_gained' => $reviewsGained,
                'review_growth_percent' => $growth['percent'],
                'review_growth_is_new' => $growth['is_new'],
                'star_counts' => $this->sumStarCounts($periodData[$key]['star_counts']),
                'reported_1star' => $this->sumCountMap($periodData[$key]['reported_1star']),
                'qr_scans' => null,
                'invitations_sent' => null,
                'failed_invitations' => null,
                'posts_posted' => null,
            ];
        }

        return [
            'location_id' => null,
            'location_uuid' => null,
            'location_name' => __('All locations'),
            'city' => null,
            'current_rating' => $this->weightedRating($latestSnapshots),
            'total_reviews' => $latestSnapshots->sum(fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count),
            'open_risk_alerts' => $this->sumCountMap($currentCounts['open_risk_alerts']),
            'unanswered_reviews' => $this->sumCountMap($currentCounts['unanswered_reviews']),
            'pending_reply_drafts' => $this->sumCountMap($currentCounts['pending_reply_drafts']),
            'pending_seo_drafts' => $this->sumCountMap($currentCounts['pending_seo_drafts']),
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

    /**
     * @return array{percent: ?float, is_new: bool}
     */
    private function reviewGrowthPercent(int $reviewsGained, ?int $previousTotal): array
    {
        if ($previousTotal === null || $previousTotal === 0) {
            return [
                'percent' => null,
                'is_new' => $reviewsGained > 0,
            ];
        }

        return [
            'percent' => round(($reviewsGained / $previousTotal) * 100, 1),
            'is_new' => false,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function reviewCountsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start): array
    {
        if ($locationIds === []) {
            return [];
        }

        return Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $start)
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
    private function starCountsByLocation(int $tenantId, array $locationIds, CarbonImmutable $start): array
    {
        if ($locationIds === []) {
            return [];
        }

        $counts = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $start)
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
    private function reported1StarByLocation(int $tenantId, array $locationIds, CarbonImmutable $start): array
    {
        if ($locationIds === []) {
            return [];
        }

        return ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('manually_reported_at', '>=', $start)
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
