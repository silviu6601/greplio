<?php

namespace App\Services\Greplio\Reporting;

use App\Constants\ReviewRequestAssetStatus;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

class QrScanMetricsService
{
    /**
     * Tenant-level aggregate QR scan metrics across all accessible locations.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioMetrics(Tenant $tenant, array $locationIds): array
    {
        $assetsQuery = ReviewRequestAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        $totalScans = (int) (clone $assetsQuery)->sum('scan_count');
        $lastScanAt = (clone $assetsQuery)->max('last_scanned_at');

        $locationsWithScans = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->whereHas('reviewRequestAssets', fn ($q) => $q->where('scan_count', '>', 0))
            ->count();

        $locationsWithoutScans = count($locationIds) - $locationsWithScans;

        $activeAssetCounts = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->withCount(['reviewRequestAssets as active_assets_count' => fn ($q) => $q->where('status', ReviewRequestAssetStatus::ACTIVE)])
            ->withCount(['reviewRequestAssets as total_assets_count'])
            ->get();

        $locationsWithActiveAsset = $activeAssetCounts->where('active_assets_count', '>', 0)->count();
        $locationsWithNoActiveAsset = $activeAssetCounts->where('active_assets_count', 0)->count();

        $topScannedLocations = $this->topScannedLocations($tenant, $locationIds, 5);

        return [
            'qr_total_scans' => $totalScans,
            'qr_locations_with_scans_count' => $locationsWithScans,
            'qr_locations_without_scans_count' => $locationsWithoutScans,
            'qr_locations_with_active_asset' => $locationsWithActiveAsset,
            'qr_locations_with_no_active_asset' => $locationsWithNoActiveAsset,
            'qr_last_scanned_at' => $lastScanAt,
            'qr_top_scanned_locations' => $topScannedLocations,
        ];
    }

    /**
     * Per-location QR scan metrics.
     *
     * @return array<string, mixed>
     */
    public function locationMetrics(Tenant $tenant, Location $location): array
    {
        $assetsQuery = ReviewRequestAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id);

        $totalScans = (int) (clone $assetsQuery)->sum('scan_count');
        $activeAssetsCount = (clone $assetsQuery)->where('status', ReviewRequestAssetStatus::ACTIVE)->count();
        $totalAssetsCount = (clone $assetsQuery)->count();
        $lastScanAt = (clone $assetsQuery)->max('last_scanned_at');

        return [
            'qr_total_scans' => $totalScans,
            'qr_active_assets_count' => $activeAssetsCount,
            'qr_total_assets_count' => $totalAssetsCount,
            'qr_last_scanned_at' => $lastScanAt,
        ];
    }

    /**
     * Batch per-location QR scan metrics for multiple locations in one query.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function batchLocationMetrics(Tenant $tenant, array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        $aggregates = ReviewRequestAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id')
            ->selectRaw('SUM(scan_count) as qr_total_scans')
            ->selectRaw('MAX(last_scanned_at) as qr_last_scanned_at')
            ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as qr_active_assets_count")
            ->selectRaw('COUNT(*) as qr_total_assets_count')
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        return collect($locationIds)->map(function (int $locationId) use ($aggregates): array {
            $row = $aggregates->get($locationId);

            return [
                'location_id' => $locationId,
                'qr_total_scans' => (int) ($row->qr_total_scans ?? 0),
                'qr_active_assets_count' => (int) ($row->qr_active_assets_count ?? 0),
                'qr_total_assets_count' => (int) ($row->qr_total_assets_count ?? 0),
                'qr_last_scanned_at' => $row->qr_last_scanned_at ?? null,
            ];
        });
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function topScannedLocations(Tenant $tenant, array $locationIds, int $limit = 5): array
    {
        if ($locationIds === []) {
            return [];
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->withSum('reviewRequestAssets as qr_total_scans', 'scan_count')
            ->withMax('reviewRequestAssets as qr_last_scanned_at', 'last_scanned_at')
            ->whereHas('reviewRequestAssets', fn ($q) => $q->where('scan_count', '>', 0))
            ->orderByDesc('qr_total_scans')
            ->limit($limit)
            ->get(['id', 'name'])
            ->map(fn (Location $location): array => [
                'location_id' => $location->id,
                'location_name' => $location->name,
                'qr_total_scans' => (int) $location->qr_total_scans,
                'qr_last_scanned_at' => $location->qr_last_scanned_at,
            ])
            ->all();
    }

    /**
     * QR scans observed inside a date window, split per location.
     *
     * Live scans come from review_request_asset_scan_events; assets that only
     * carry a legacy single scan (scan_count = 1 with no event rows) are still
     * counted once so historical QR activity is not lost.
     *
     * @param  array<int, int>  $locationIds
     * @return array{total: int, by_location: array<int, int>}
     */
    public function scanTotalsForPeriod(int $tenantId, array $locationIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $window = $this->scanTotalsForWindows($tenantId, $locationIds, ['window' => [$start, $end]])['window'];

        return ['total' => $window['total'], 'by_location' => $window['by_location']];
    }

    /**
     * Batched period QR scans for many windows at once (two queries total, no
     * per-window / per-metric query explosion).
     *
     * Live scans come from review_request_asset_scan_events; assets that only
     * carry a legacy single scan (scan_count = 1 with no event rows) are counted
     * once each, so no scan is double counted.
     *
     * @param  array<int, int>  $locationIds
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable}>  $windows
     * @return array<string, array{total: int, by_location: array<int, int>}>
     */
    public function scanTotalsForWindows(int $tenantId, array $locationIds, array $windows): array
    {
        $empty = array_map(
            static fn (): array => ['total' => 0, 'by_location' => []],
            $windows,
        );

        if ($locationIds === [] || $windows === []) {
            return $empty;
        }

        $eventTable = (new ReviewRequestAssetScanEvent)->getTable();
        $assetTable = (new ReviewRequestAsset)->getTable();

        $rangeStart = min(array_map(static fn (array $window): CarbonImmutable => $window[0], $windows));
        $rangeEnd = max(array_map(static fn (array $window): CarbonImmutable => $window[1], $windows));

        $events = ReviewRequestAssetScanEvent::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('scanned_at', '>=', $rangeStart)
            ->where('scanned_at', '<', $rangeEnd)
            ->get(['location_id', 'scanned_at']);

        $legacyScans = ReviewRequestAsset::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $locationIds)
            ->where('scan_count', 1)
            ->whereNotNull('last_scanned_at')
            ->where('last_scanned_at', '>=', $rangeStart)
            ->whereNotExists(function (QueryBuilder $query) use ($eventTable, $assetTable): QueryBuilder {
                return $query
                    ->selectRaw('1')
                    ->from($eventTable)
                    ->whereColumn($eventTable.'.review_request_asset_id', $assetTable.'.id');
            })
            ->get(['location_id', 'last_scanned_at']);

        $scans = $events->toBase()->map(fn (ReviewRequestAssetScanEvent $event): array => [
            'location_id' => (int) $event->location_id,
            'scanned_at' => $event->scanned_at,
        ])->merge(
            $legacyScans->toBase()->map(fn (ReviewRequestAsset $asset): array => [
                'location_id' => (int) $asset->location_id,
                'scanned_at' => $asset->last_scanned_at,
            ]),
        )->filter(fn (array $scan): bool => $scan['scanned_at'] !== null);

        $totals = $empty;

        foreach ($scans as $scan) {
            $scannedAt = CarbonImmutable::instance($scan['scanned_at']);

            foreach ($windows as $key => [$start, $end]) {
                if ($scannedAt->gte($start) && $scannedAt->lt($end)) {
                    $totals[$key]['by_location'][$scan['location_id']] = ($totals[$key]['by_location'][$scan['location_id']] ?? 0) + 1;
                    $totals[$key]['total']++;
                }
            }
        }

        return $totals;
    }
}
