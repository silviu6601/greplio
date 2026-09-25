<?php

namespace App\Services\Greplio\Reporting;

use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use App\Services\Greplio\LocationPerformanceTableService;
use Carbon\CarbonImmutable;

/**
 * Dashboard portfolio statistics: the overall Google rating, the official
 * review total, and the QR scan volume for the selected period, compared with
 * the previous equal-length period — for the whole portfolio and per location.
 *
 * Truth rules: the rating and review total come from the latest Google profile
 * data (business_profile_snapshots, via LocationPerformanceTableService), never
 * from synced review rows. Synced review rows and QR scan events only describe
 * recent activity. Pure reads — no provider calls, no AI, no writes.
 */
class PortfolioStatisticsService
{
    public function __construct(
        private readonly LocationPerformanceTableService $performance,
        private readonly QrScanMetricsService $qrScans,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function forTenant(Tenant $tenant, array $locationIds, string $period): array
    {
        $period = GreplioDashboardTrendService::isValidPeriod($period)
            ? $period
            : GreplioDashboardTrendService::DEFAULT_PERIOD;
        $periodLabel = GreplioDashboardTrendService::periodLabel($period);
        $now = CarbonImmutable::now();
        $periodStart = GreplioDashboardTrendService::periodStart($period, $now);
        $previousStart = $periodStart->subDays(GreplioDashboardTrendService::PERIOD_DAYS[$period]);

        $performance = $this->performance->executiveSummary(
            (int) $tenant->id,
            $locationIds,
            $periodStart,
            $now,
        );

        /*
         * Scope every period fact to exactly the locations the executive
         * summary reports (archived locations are excluded there), so the
         * portfolio totals always reconcile with the per-location rows.
         */
        $scopeIds = collect($performance['locations'] ?? [])
            ->map(fn (array $row): int => (int) $row['location_id'])
            ->values()
            ->all();

        $qrCurrent = $this->qrScans->scanTotalsForPeriod((int) $tenant->id, $scopeIds, $periodStart, $now);
        $qrPrevious = $this->qrScans->scanTotalsForPeriod((int) $tenant->id, $scopeIds, $previousStart, $periodStart);
        $reviewsCurrent = $this->observedReviews((int) $tenant->id, $scopeIds, $periodStart, $now);
        $reviewsPrevious = $this->observedReviews((int) $tenant->id, $scopeIds, $previousStart, $periodStart);
        $qrAssets = $this->qrScans->batchLocationMetrics($tenant, $scopeIds)->keyBy('location_id');

        $locations = collect($performance['locations'] ?? [])
            ->map(function (array $row) use ($qrCurrent, $qrPrevious, $reviewsCurrent, $reviewsPrevious, $qrAssets): array {
                $locationId = (int) $row['location_id'];
                $scans = (int) ($qrCurrent['by_location'][$locationId] ?? 0);
                $previousScans = (int) ($qrPrevious['by_location'][$locationId] ?? 0);
                $observed = (int) ($reviewsCurrent[$locationId] ?? 0);
                $previousObserved = (int) ($reviewsPrevious[$locationId] ?? 0);
                $qrAssetsCount = (int) ($qrAssets->get($locationId)['qr_total_assets_count'] ?? 0);
                $scanPercent = $this->percentChange($scans, $previousScans);
                $observedPercent = $this->percentChange($observed, $previousObserved);

                return [
                    'location_id' => $locationId,
                    'location_name' => $row['location_name'],
                    'city' => $row['city'],
                    'rating' => $row['current_rating'],
                    'rating_change' => $row['rating_change'],
                    'total_reviews' => $row['total_reviews'],
                    'start_total_reviews' => $row['start_total_reviews'],
                    'review_growth_percent' => $row['review_growth_percent'],
                    'review_growth_absolute' => $row['review_growth_absolute'],
                    'reviews_observed' => $observed,
                    'reviews_observed_previous' => $previousObserved,
                    'reviews_observed_percent' => $observedPercent,
                    'qr_scans' => $scans,
                    'qr_scans_previous' => $previousScans,
                    'qr_scans_percent' => $scanPercent,
                    // Measurement is unavailable where no review QR asset exists.
                    'qr_measured' => $qrAssetsCount > 0,
                    'qr_assets' => $qrAssetsCount,
                ];
            })
            ->values()
            ->all();

        $rating = $performance['rating'];
        $ratingChange = $performance['rating_change'];
        $totalReviews = $performance['total_reviews'];
        $reviewGrowthPercent = $performance['review_growth_percent'];
        $reviewGrowthAbsolute = $performance['review_growth_absolute'];
        $startTotalReviews = $performance['start_total_reviews'];
        $qrTotal = (int) $qrCurrent['total'];
        $qrPreviousTotal = (int) $qrPrevious['total'];
        $qrPercent = $this->percentChange($qrTotal, $qrPreviousTotal);
        $observedTotal = (int) array_sum($reviewsCurrent);
        $observedPreviousTotal = (int) array_sum($reviewsPrevious);
        $observedPercent = $this->percentChange($observedTotal, $observedPreviousTotal);
        $qrTrackedLocations = collect($locations)->where('qr_measured', true)->count();
        $qrMeasured = $locations !== [] && $qrTrackedLocations > 0;
        $coverage = $qrMeasured && $qrTrackedLocations < count($locations)
            ? __(':tracked/:total locations have review QR codes', [
                'tracked' => $qrTrackedLocations,
                'total' => count($locations),
            ])
            : null;

        return [
            'period' => $period,
            'period_label' => $periodLabel,
            'has_locations' => $locations !== [],
            'has_data' => $rating !== null || $totalReviews !== null || $qrTotal > 0,
            'qr_measured' => $qrMeasured,
            'qr_tracked_locations' => $qrTrackedLocations,
            'qr_locations_total' => count($locations),
            'kpis' => [
                [
                    'key' => 'rating',
                    'value' => $rating === null ? '—' : number_format((float) $rating, 2, '.', ''),
                    'label' => __('Overall Google rating'),
                    'context' => $rating === null
                        ? __('Waiting for Google profile data')
                        : $this->ratingContext($ratingChange, $periodLabel),
                    'direction' => $this->direction($ratingChange, 0.005),
                    'semantic' => $this->semantic($ratingChange, 0.005),
                    'tooltip' => __('Weighted average rating from the latest Google profile data across all locations.'),
                ],
                [
                    'key' => 'total_reviews',
                    'value' => $totalReviews === null ? '—' : number_format((int) $totalReviews),
                    'label' => __('Total Google reviews'),
                    'context' => $totalReviews === null || $startTotalReviews === null
                        ? __('Waiting for Google profile data')
                        : $this->countContext($reviewGrowthPercent, $reviewGrowthAbsolute, (int) $totalReviews, (int) $startTotalReviews),
                    'direction' => $this->direction($reviewGrowthAbsolute, 0.5),
                    'semantic' => $this->semantic($reviewGrowthAbsolute, 0.5, downTone: 'neutral'),
                    'tooltip' => __('Official review total from the latest Google profile data.'),
                ],
                [
                    'key' => 'new_reviews',
                    'value' => number_format($observedTotal),
                    'label' => __('New reviews'),
                    'context' => $this->countContext($observedPercent, $observedTotal - $observedPreviousTotal, $observedTotal, $observedPreviousTotal),
                    'direction' => $this->direction($observedTotal - $observedPreviousTotal, 0.5),
                    'semantic' => $this->semantic($observedTotal - $observedPreviousTotal, 0.5, downTone: 'neutral'),
                    'tooltip' => __('Google reviews observed in the selected period.'),
                ],
                [
                    'key' => 'qr_scans',
                    'value' => $qrMeasured ? number_format($qrTotal) : '—',
                    'label' => __('QR scans'),
                    'context' => $qrMeasured
                        ? trim($this->countContext($qrPercent, $qrTotal - $qrPreviousTotal, $qrTotal, $qrPreviousTotal).($coverage === null ? '' : ' · '.$coverage))
                        : __('Not measured — no review QR codes yet'),
                    'direction' => $qrMeasured ? $this->direction($qrTotal - $qrPreviousTotal, 0.5) : 'flat',
                    'semantic' => $qrMeasured ? $this->semantic($qrTotal - $qrPreviousTotal, 0.5, downTone: 'neutral') : 'neutral',
                    'tooltip' => __('Times customers scanned a review QR code in the selected period.'),
                ],
            ],
            'locations' => $locations,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    /**
     * Step 36B.4.3 — customer review periods use reviews.reviewed_at (the date
     * the Google review was written/received). Rows without a review date are
     * never silently backfilled from the import timestamp.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, int>
     */
    private function observedReviews(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($locationIds === []) {
            return [];
        }

        return Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->whereNotNull('reviewed_at')
            ->where('reviewed_at', '>=', $start)
            ->where('reviewed_at', '<', $end)
            ->selectRaw('location_id, COUNT(*) as cnt')
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    private function percentChange(int $current, int $previous): ?float
    {
        return PeriodComparison::percentChange($current, $previous);
    }

    private function ratingContext(?float $change, string $periodLabel): string
    {
        if ($change === null) {
            return __('No previous-period rating to compare with.');
        }

        if (abs($change) < 0.005) {
            return __('No rating change :period.', ['period' => $periodLabel]);
        }

        return __(':change vs previous period', [
            'change' => ($change > 0 ? '+' : '−').number_format(abs($change), 2, '.', ''),
        ]);
    }

    /**
     * Honest period comparison copy for count metrics.
     *
     * A zero baseline never produces an invented or infinite percentage, and a
     * drop to zero always shows the baseline it dropped from so a tiny previous
     * period is never read as a meaningful collapse.
     */
    private function countContext(?float $percent, ?int $delta, int $current, int $previous): string
    {
        if ($delta === null) {
            return __('No previous-period data to compare with.');
        }

        if ($previous === 0 && $current === 0) {
            return __('No change vs previous period');
        }

        if ($previous === 0) {
            return __('+:count vs previous period', ['count' => number_format($current)]);
        }

        if ($current === 0) {
            return __('0 · :previous in previous period', ['previous' => number_format($previous)]);
        }

        if ($percent === null || abs($percent) < 0.05) {
            return __('No change vs previous period');
        }

        return __(':percent vs previous period (:delta)', [
            'percent' => ($percent > 0 ? '+' : '−').number_format(abs($percent), 1, '.', '').'%',
            'delta' => ($current - $previous > 0 ? '+' : '−').number_format(abs($current - $previous)),
        ]);
    }

    private function direction(float|int|null $value, float $materialAt): ?string
    {
        if ($value === null || abs((float) $value) < $materialAt) {
            return 'flat';
        }

        return $value > 0 ? 'up' : 'down';
    }

    private function semantic(float|int|null $value, float $materialAt, string $downTone = 'warning'): string
    {
        if ($value === null || abs((float) $value) < $materialAt) {
            return 'neutral';
        }

        // Direction semantics stay explicit per metric: the shared helper owns
        // the up/down rules, callers own the tone they want for a decline.
        return $value > 0 ? 'positive' : $downTone;
    }
}
