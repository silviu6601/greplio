<?php

namespace App\Services\Greplio\Reporting;

use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\Tenant;
use Illuminate\Support\Collection;

class ReviewRequestMetricsService
{
    /**
     * Tenant-level aggregate review request metrics across all accessible locations.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioMetrics(Tenant $tenant, array $locationIds): array
    {
        if ($locationIds === []) {
            return $this->emptyPortfolio();
        }

        $campaignsQuery = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        $totalCampaigns = (clone $campaignsQuery)->count();
        $totalSentCount = (int) (clone $campaignsQuery)->sum('sent_count');
        $totalFailedCount = (int) (clone $campaignsQuery)->sum('failed_count');
        $totalSkippedCount = (int) (clone $campaignsQuery)->sum('skipped_count');
        $lastSentAt = (clone $campaignsQuery)->max('last_sent_at');

        $locationsWithCampaigns = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->whereHas('reviewRequestCampaigns')
            ->count();

        $locationsWithoutCampaigns = count($locationIds) - $locationsWithCampaigns;

        $topRequestLocations = $this->topRequestLocations($tenant, $locationIds, 5);

        return [
            'review_requests_total_campaigns' => $totalCampaigns,
            'review_requests_total_sent' => $totalSentCount,
            'review_requests_total_failed' => $totalFailedCount,
            'review_requests_total_skipped' => $totalSkippedCount,
            'review_requests_last_sent_at' => $lastSentAt,
            'review_requests_locations_with' => $locationsWithCampaigns,
            'review_requests_locations_without' => $locationsWithoutCampaigns,
            'review_requests_top_locations' => $topRequestLocations,
        ];
    }

    /**
     * Per-location review request metrics.
     *
     * @return array<string, mixed>
     */
    public function locationMetrics(Tenant $tenant, Location $location): array
    {
        $campaignsQuery = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id);

        $totalCampaigns = (clone $campaignsQuery)->count();
        $totalSent = (int) (clone $campaignsQuery)->sum('sent_count');
        $totalFailed = (int) (clone $campaignsQuery)->sum('failed_count');
        $totalSkipped = (int) (clone $campaignsQuery)->sum('skipped_count');
        $lastSentAt = (clone $campaignsQuery)->max('last_sent_at');

        $recipientPending = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('status', 'pending')
            ->count();

        return [
            'review_requests_total_campaigns' => $totalCampaigns,
            'review_requests_total_sent' => $totalSent,
            'review_requests_total_failed' => $totalFailed,
            'review_requests_total_skipped' => $totalSkipped,
            'review_requests_pending' => $recipientPending,
            'review_requests_last_sent_at' => $lastSentAt,
        ];
    }

    /**
     * Batch per-location review request metrics for multiple locations.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function batchLocationMetrics(Tenant $tenant, array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        $campaignAggregates = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id')
            ->selectRaw('COUNT(*) as total_campaigns')
            ->selectRaw('SUM(sent_count) as total_sent')
            ->selectRaw('SUM(failed_count) as total_failed')
            ->selectRaw('SUM(skipped_count) as total_skipped')
            ->selectRaw('MAX(last_sent_at) as last_sent_at')
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $recipientPending = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', 'pending')
            ->selectRaw('location_id, COUNT(*) as pending_count')
            ->groupBy('location_id')
            ->pluck('pending_count', 'location_id');

        return collect($locationIds)->map(function (int $locationId) use ($campaignAggregates, $recipientPending): array {
            $row = $campaignAggregates->get($locationId);

            return [
                'location_id' => $locationId,
                'review_requests_total_campaigns' => (int) ($row->total_campaigns ?? 0),
                'review_requests_total_sent' => (int) ($row->total_sent ?? 0),
                'review_requests_total_failed' => (int) ($row->total_failed ?? 0),
                'review_requests_total_skipped' => (int) ($row->total_skipped ?? 0),
                'review_requests_pending' => (int) ($recipientPending[$locationId] ?? 0),
                'review_requests_last_sent_at' => $row->last_sent_at ?? null,
            ];
        });
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    public function topRequestLocations(Tenant $tenant, array $locationIds, int $limit = 5): array
    {
        if ($locationIds === []) {
            return [];
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->withSum('reviewRequestCampaigns as total_sent', 'sent_count')
            ->withMax('reviewRequestCampaigns as last_sent_at', 'last_sent_at')
            ->whereHas('reviewRequestCampaigns')
            ->orderByDesc('total_sent')
            ->limit($limit)
            ->get(['id', 'name'])
            ->map(fn (Location $location): array => [
                'location_id' => $location->id,
                'location_name' => $location->name,
                'total_sent' => (int) $location->total_sent,
                'last_sent_at' => $location->last_sent_at,
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPortfolio(): array
    {
        return [
            'review_requests_total_campaigns' => 0,
            'review_requests_total_sent' => 0,
            'review_requests_total_failed' => 0,
            'review_requests_total_skipped' => 0,
            'review_requests_last_sent_at' => null,
            'review_requests_locations_with' => 0,
            'review_requests_locations_without' => 0,
            'review_requests_top_locations' => [],
        ];
    }
}
