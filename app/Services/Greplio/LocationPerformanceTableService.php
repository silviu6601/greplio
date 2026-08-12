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
use Illuminate\Support\Collection;

class LocationPerformanceTableService
{
    /**
     * @param  array<int, int>  $locationIds
     * @param  string  $period  '1d', '7d', '3m', '6m', '12m'
     * @return array{period_start: CarbonImmutable, rows: array<int, array<string, mixed>>}
     */
    public function build(int $tenantId, array $locationIds, string $period = '7d'): array
    {
        $now = CarbonImmutable::now();
        $periodStart = $this->resolvePeriodStart($now, $period);

        $locations = Location::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get(['id', 'name', 'tenant_id', 'city']);

        $latestSnapshots = $this->latestSnapshots($tenantId, $locationIds);
        $previousSnapshots = $this->previousSnapshots($tenantId, $locationIds, $periodStart);

        $rows = [];

        foreach ($locations as $location) {
            $snapshot = $latestSnapshots[$location->id] ?? null;
            $prevSnapshot = $previousSnapshots[$location->id] ?? null;
            $locIds = [$location->id];

            $rows[] = [
                'location_id' => $location->id,
                'location_name' => $location->name,
                'city' => $location->city,
                'address' => $location->city,
                'rating' => $snapshot?->rating,
                'rating_previous' => $prevSnapshot?->rating,
                'total_reviews' => $snapshot?->review_count ?? 0,
                'total_reviews_previous' => $prevSnapshot?->review_count,
                'star_counts' => $snapshot?->rating_distribution ?? [],
                'star_counts_previous' => $prevSnapshot?->rating_distribution ?? [],
                'period_review_count' => $this->periodReviewCount($tenantId, $locIds, $periodStart),
                'period_star_counts' => $this->periodStarCounts($tenantId, $locIds, $periodStart),
                'open_risk_alerts' => $this->openRiskAlerts($tenantId, $locIds),
                'unanswered_reviews' => $this->unansweredReviews($tenantId, $locIds),
                'pending_reply_drafts' => $this->pendingReplyDrafts($tenantId, $locIds),
                'pending_seo_suggestions' => $this->pendingSeoSuggestions($tenantId, $locIds),
                'period_reported_1star' => $this->periodReported1Star($tenantId, $locIds, $periodStart),
            ];
        }

        $rollup = null;
        if (count($rows) > 0) {
            $rollup = $this->buildRollup($rows, $latestSnapshots, $locationIds, $tenantId, $periodStart);
        }

        return [
            'period_start' => $periodStart,
            'rows' => $rollup !== null ? array_merge([$rollup], $rows) : $rows,
        ];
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
     * @return Collection<int, BusinessProfileSnapshot>
     */
    private function latestSnapshots(int $tenantId, array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->get()
            ->unique('location_id')
            ->keyBy('location_id');
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, BusinessProfileSnapshot>
     */
    private function previousSnapshots(int $tenantId, array $locationIds, CarbonImmutable $periodStart): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('synced_at', '<', $periodStart)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->get()
            ->unique('location_id')
            ->keyBy('location_id');
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function periodReviewCount(int $tenantId, array $locationIds, CarbonImmutable $periodStart): int
    {
        return Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $periodStart)
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function periodStarCounts(int $tenantId, array $locationIds, CarbonImmutable $periodStart): array
    {
        $counts = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('created_at', '>=', $periodStart)
            ->selectRaw('rating, COUNT(*) as cnt')
            ->groupBy('rating')
            ->pluck('cnt', 'rating')
            ->map(fn (mixed $c): int => (int) $c)
            ->all();

        $result = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        foreach ($counts as $rating => $cnt) {
            $result[(int) $rating] = $cnt;
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function periodReported1Star(int $tenantId, array $locationIds, CarbonImmutable $periodStart): int
    {
        return ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('manually_reported_at', '>=', $periodStart)
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function openRiskAlerts(int $tenantId, array $locationIds): int
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function unansweredReviews(int $tenantId, array $locationIds): int
    {
        return Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('is_answered', false)
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function pendingReplyDrafts(int $tenantId, array $locationIds): int
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function pendingSeoSuggestions(int $tenantId, array $locationIds): int
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', ['suggested', 'accepted', 'planned'])
            ->count();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function buildRollup(array $rows, Collection $snapshots, array $locationIds, int $tenantId, CarbonImmutable $periodStart): array
    {
        $totalReviews = $snapshots->sum(fn (BusinessProfileSnapshot $s): int => (int) ($s->review_count ?? 0));
        $weightedRating = $totalReviews > 0
            ? round($snapshots->sum(fn (BusinessProfileSnapshot $s): float => (float) ($s->rating ?? 0) * (int) ($s->review_count ?? 0)) / $totalReviews, 2)
            : null;

        $starCounts = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        foreach ($snapshots as $snapshot) {
            $dist = $snapshot->rating_distribution;
            if (! is_array($dist)) {
                continue;
            }
            foreach ($starCounts as $star => $_) {
                $starCounts[$star] += (int) ($dist[$star] ?? $dist[(string) $star] ?? 0);
            }
        }

        return [
            'location_id' => null,
            'location_name' => __('All locations'),
            'city' => null,
            'address' => null,
            'rating' => $weightedRating,
            'rating_previous' => null,
            'total_reviews' => $totalReviews,
            'total_reviews_previous' => null,
            'star_counts' => $starCounts,
            'star_counts_previous' => [],
            'period_review_count' => $this->periodReviewCount($tenantId, $locationIds, $periodStart),
            'period_star_counts' => $this->periodStarCounts($tenantId, $locationIds, $periodStart),
            'open_risk_alerts' => $this->openRiskAlerts($tenantId, $locationIds),
            'unanswered_reviews' => $this->unansweredReviews($tenantId, $locationIds),
            'pending_reply_drafts' => $this->pendingReplyDrafts($tenantId, $locationIds),
            'pending_seo_suggestions' => $this->pendingSeoSuggestions($tenantId, $locationIds),
            'period_reported_1star' => $this->periodReported1Star($tenantId, $locationIds, $periodStart),
        ];
    }
}
