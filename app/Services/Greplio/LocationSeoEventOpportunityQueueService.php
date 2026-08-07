<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoEventOpportunity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LocationSeoEventOpportunityQueueService
{
    public const MAX_DEFAULT_QUEUE = 30;

    /**
     * Get curated default queue: use_this first (all), then top check_first (capped).
     *
     * @return Collection<int, LocationSeoEventOpportunity>
     */
    public function getDefaultQueue(int $tenantId): Collection
    {
        $base = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->whereIn('owner_action', ['use_this', 'check_first'])
            ->with(['location', 'suggestions']);

        // All use_this rows first (they are the best opportunities)
        $useThis = (clone $base)
            ->where('owner_action', 'use_this')
            ->orderBy('business_fit_score', 'desc')
            ->orderBy('actionability_score', 'desc')
            ->get();

        $remaining = self::MAX_DEFAULT_QUEUE - $useThis->count();

        if ($remaining <= 0) {
            return $useThis;
        }

        // Top check_first rows (ranked by quality)
        $checkFirst = (clone $base)
            ->where('owner_action', 'check_first')
            ->whereNotNull('event_date')
            ->where('business_fit', '!=', 'not_suitable')
            ->where('opportunity_kind', '!=', 'event_directory')
            ->where('opportunity_kind', '!=', 'attraction_or_things_to_do')
            ->orderBy('business_fit_score', 'desc')
            ->orderBy('actionability_score', 'desc')
            ->orderBy('quality_score', 'desc')
            ->take($remaining)
            ->get();

        return $useThis->merge($checkFirst);
    }

    /**
     * @return array<string, int>
     */
    public function summary(int $tenantId): array
    {
        $base = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true);

        $useThis = (clone $base)->where('owner_action', 'use_this')->count();
        $checkFirst = (clone $base)->where('owner_action', 'check_first')->count();
        $notGoodFit = (clone $base)->where('owner_action', 'not_a_good_fit')->count();
        $historical = (clone $base)->where('owner_action', 'historical')->count();
        $hidden = $notGoodFit + $historical;
        $withDrafts = (clone $base)->whereHas('suggestions')->count();
        $queueCount = $this->getDefaultQueue($tenantId)->count();

        return [
            'use_this' => $useThis,
            'check_first' => $checkFirst,
            'not_good_fit' => $notGoodFit,
            'historical' => $historical,
            'hidden' => $hidden,
            'curated_queue' => $queueCount,
            'drafts' => $withDrafts,
        ];
    }

    /**
     * @return array<int, int>
     */
    public function getDefaultQueueIds(int $tenantId): array
    {
        return $this->getDefaultQueue($tenantId)->pluck('id')->toArray();
    }

    /**
     * Scope the query to the curated default queue.
     */
    public function scopeDefaultQueue(Builder $query, int $tenantId): Builder
    {
        $ids = $this->getDefaultQueueIds($tenantId);

        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', $ids);
    }
}
