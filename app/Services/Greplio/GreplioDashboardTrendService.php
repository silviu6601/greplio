<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Review;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Step 24A — bounded trend data for the at-a-glance home dashboard.
 *
 * Pure reads over persisted Google owner metrics (business_profile_snapshots)
 * and synced review rows. No provider calls, no AI, no writes. Intermediate
 * rating points are never fabricated: a bucket without a real snapshot
 * observation stays empty (null) so sparse history renders honestly, and an
 * insufficient-history state is reported instead of a made-up curve.
 */
class GreplioDashboardTrendService
{
    public const DEFAULT_PERIOD = '30d';

    /**
     * @var array<string, int>
     */
    public const PERIOD_DAYS = ['7d' => 7, '30d' => 30, '90d' => 90];

    public static function isValidPeriod(string $period): bool
    {
        return array_key_exists($period, self::PERIOD_DAYS);
    }

    public static function periodLabel(string $period): string
    {
        return match ($period) {
            '7d' => __('Last 7 days'),
            '90d' => __('Last 90 days'),
            default => __('Last 30 days'),
        };
    }

    public static function periodStart(string $period, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now = $now ?? CarbonImmutable::now();
        $days = self::PERIOD_DAYS[$period] ?? self::PERIOD_DAYS[self::DEFAULT_PERIOD];

        return $now->subDays($days)->startOfDay();
    }

    /**
     * Step 24A.1 — Google rating trend from persisted owner metrics, as-of
     * each observation bucket.
     *
     * Each emitted bucket uses the latest snapshot per location at or before
     * the bucket end (the portfolio owner rating as of that moment), so a
     * location contributes exactly once per point. Averaging every snapshot
     * inside a bucket double-counted locations that synced more than once and
     * made the final point disagree with the headline current rating. Buckets
     * without a real observation stay empty, so sparse history is never
     * padded, and the last point agrees with the headline KPI whenever the
     * latest snapshot falls inside it.
     *
     * @param  array<int, int>  $locationIds
     * @return array{labels: array<int, string>, data: array<int, float|null>, has_history: bool, observations: int}
     */
    public function reputationTrend(int $tenantId, array $locationIds, string $period, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $buckets = $this->buckets($period, $now);

        if ($locationIds === [] || $buckets === []) {
            return ['labels' => [], 'data' => [], 'has_history' => false, 'observations' => 0];
        }

        // A bounded lookback before the period start provides the last known
        // rating for a location that has not synced again yet.
        $snapshotsByLocation = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('synced_at', '>=', $buckets[0]['start']->subDays(30))
            ->where('synced_at', '<=', $now)
            ->orderBy('synced_at')
            ->get(['location_id', 'rating', 'review_count', 'synced_at'])
            ->groupBy('location_id');

        $labels = [];
        $data = [];
        $observations = 0;

        foreach ($buckets as $bucket) {
            $labels[] = $bucket['label'];

            $hasNewObservation = false;
            $latestPerLocation = collect();

            foreach ($snapshotsByLocation as $locationSnapshots) {
                $asOf = $locationSnapshots->filter(function (BusinessProfileSnapshot $snapshot) use ($bucket): bool {
                    $syncedAt = $this->asCarbon($snapshot->synced_at);

                    return $syncedAt !== null && $syncedAt->lt($bucket['end']);
                });

                if ($asOf->isEmpty()) {
                    continue;
                }

                $latestPerLocation->put($asOf->last()->location_id, $asOf->last());

                if (! $hasNewObservation) {
                    $hasNewObservation = $locationSnapshots->contains(function (BusinessProfileSnapshot $snapshot) use ($bucket): bool {
                        $syncedAt = $this->asCarbon($snapshot->synced_at);

                        return $syncedAt !== null
                            && $syncedAt->gte($bucket['start'])
                            && $syncedAt->lt($bucket['end']);
                    });
                }
            }

            $rating = $hasNewObservation ? $this->weightedRating($latestPerLocation) : null;

            if ($rating === null) {
                $data[] = null;

                continue;
            }

            $observations++;
            $data[] = round($rating, 2);
        }

        return [
            'labels' => $labels,
            'data' => $data,
            'has_history' => $observations >= 2,
            'observations' => $observations,
        ];
    }

    /**
     * Review volume trend over the selected period.
     *
     * @param  array<int, int>  $locationIds
     * @return array{labels: array<int, string>, total: array<int, int>, low_star: array<int, int>, has_data: bool, total_count: int, low_star_count: int}
     */
    public function reviewActivity(int $tenantId, array $locationIds, string $period, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $buckets = $this->buckets($period, $now);

        $reviews = $locationIds === []
            ? collect()
            : Review::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', $buckets[0]['start'] ?? $now->subDays(30))
                ->where('created_at', '<=', $now)
                ->get(['id', 'rating', 'created_at']);

        $labels = [];
        $total = [];
        $lowStar = [];

        foreach ($buckets as $bucket) {
            $labels[] = $bucket['label'];
            $inBucket = $reviews->filter(
                function (Review $review) use ($bucket): bool {
                    $createdAt = $this->asCarbon($review->created_at);

                    return $createdAt !== null
                        && $createdAt->gte($bucket['start'])
                        && $createdAt->lt($bucket['end']);
                },
            );
            $total[] = $inBucket->count();
            $lowStar[] = $inBucket->filter(fn (Review $review): bool => (int) $review->rating <= 2)->count();
        }

        return [
            'labels' => $labels,
            'total' => $total,
            'low_star' => $lowStar,
            'has_data' => array_sum($total) > 0,
            'total_count' => array_sum($total),
            'low_star_count' => array_sum($lowStar),
        ];
    }

    /**
     * @return array<int, array{label: string, start: CarbonImmutable, end: CarbonImmutable}>
     */
    private function buckets(string $period, CarbonImmutable $now): array
    {
        $days = self::PERIOD_DAYS[$period] ?? self::PERIOD_DAYS[self::DEFAULT_PERIOD];
        $bucketSize = match (true) {
            $days <= 7 => 1,
            $days <= 30 => 2,
            default => 7,
        };

        $start = $now->subDays($days)->startOfDay();
        $buckets = [];

        for ($cursor = $start; $cursor->lt($now); $cursor = $cursor->addDays($bucketSize)) {
            $end = $cursor->addDays($bucketSize);
            $buckets[] = [
                'label' => $cursor->format('M j'),
                'start' => $cursor,
                'end' => $end,
            ];
        }

        return $buckets;
    }

    /**
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     */
    private function weightedRating(Collection $snapshots): ?float
    {
        $weighted = 0.0;
        $weight = 0;

        foreach ($snapshots as $snapshot) {
            if ($snapshot->rating === null) {
                continue;
            }

            $count = max(1, (int) $snapshot->review_count);
            $weighted += (float) $snapshot->rating * $count;
            $weight += $count;
        }

        return $weight > 0 ? $weighted / $weight : null;
    }

    private function asCarbon(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::instance($value);
    }
}
