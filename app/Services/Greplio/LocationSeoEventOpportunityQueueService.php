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
            ->whereNotIn('owner_action', ['not_a_good_fit', 'historical'])
            ->with(['location', 'suggestions']);

        // Prioritize specific events and seasonal prompts over directories
        $specific = (clone $base)
            ->whereIn('opportunity_kind', ['specific_event', 'seasonal_prompt'])
            ->whereNotNull('event_date')
            ->orderBy('business_fit_score', 'desc')
            ->orderBy('actionability_score', 'desc')
            ->get();

        $remaining = self::MAX_DEFAULT_QUEUE - $specific->count();

        if ($remaining <= 0) {
            return $specific->take(self::MAX_DEFAULT_QUEUE);
        }

        $other = (clone $base)
            ->whereNotIn('opportunity_kind', ['specific_event', 'seasonal_prompt'])
            ->whereNotNull('event_date')
            ->orderBy('business_fit_score', 'desc')
            ->orderBy('actionability_score', 'desc')
            ->take($remaining)
            ->get();

        return $specific->merge($other);
    }

    /**
     * @return array<string, int>
     */
    public function summary(int $tenantId): array
    {
        $base = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true);

        $allCanonical = (clone $base)->count();
        $useThis = (clone $base)->where('owner_action', 'use_this')->count();
        $checkFirst = (clone $base)->where('owner_action', 'check_first')->count();
        $notGoodFit = (clone $base)->where('owner_action', 'not_a_good_fit')->count();
        $historical = (clone $base)->where('owner_action', 'historical')->count();
        $withDrafts = (clone $base)->whereHas('suggestions')->count();
        $queueCount = $this->getDefaultQueue($tenantId)->count();
        $hiddenFromQueue = $allCanonical - $queueCount;

        return [
            'use_this' => $useThis,
            'check_first' => $checkFirst,
            'hidden_from_queue' => $hiddenFromQueue,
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
