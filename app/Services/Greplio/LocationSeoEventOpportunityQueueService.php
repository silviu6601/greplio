<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoEventOpportunity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LocationSeoEventOpportunityQueueService
{
    public const MAX_DEFAULT_QUEUE = 30;

    /**
     * Action queue: ready_to_draft + clean review_existing_draft from specific_event/seasonal_prompt only.
     * Excludes source_draft_needs_verification, choose_event_first, and non-specific source pages.
     */
    public function getActionQueue(int $tenantId): Collection
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->where(function (Builder $q): void {
                $q->where('owner_action_v2', 'ready_to_draft')
                    ->orWhere(function (Builder $q2): void {
                        $q2->where('owner_action_v2', 'review_existing_draft')
                            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt']);
                    });
            })
            ->with(['location', 'suggestions'])
            ->orderByRaw("FIELD(owner_action_v2, 'ready_to_draft', 'review_existing_draft')")
            ->orderBy('business_fit_score', 'desc')
            ->get();
    }

    /**
     * Event sources: choose_event_first only, capped.
     */
    public function getEventSources(int $tenantId): Collection
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->where('owner_action_v2', 'choose_event_first')
            ->with(['location', 'suggestions'])
            ->whereNotNull('event_date')
            ->orderBy('business_fit_score', 'desc')
            ->take(self::MAX_DEFAULT_QUEUE)
            ->get();
    }

    /**
     * Drafts needing source check: source_draft_needs_verification rows.
     */
    public function getDraftCleanup(int $tenantId): Collection
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->where('owner_action_v2', 'source_draft_needs_verification')
            ->with(['location', 'suggestions'])
            ->orderBy('business_fit_score', 'desc')
            ->get();
    }

    /**
     * @return array<string, int>
     */
    public function summary(int $tenantId): array
    {
        $base = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true);

        $readyEvents = (clone $base)->where('owner_action_v2', 'ready_to_draft')->count();
        $cleanReviewDrafts = (clone $base)->where('owner_action_v2', 'review_existing_draft')
            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt'])->count();
        $sourceDraftCheck = (clone $base)->where('owner_action_v2', 'source_draft_needs_verification')->count();
        $chooseEvent = (clone $base)->where('owner_action_v2', 'choose_event_first')->count();
        $skipCount = (clone $base)->where('owner_action_v2', 'skip')->count();
        $historicalCount = (clone $base)->where('owner_action_v2', 'historical')->count();
        $hidden = $skipCount + $historicalCount;
        $drafts = (clone $base)->whereHas('suggestions')->count();
        $actionQueue = $this->getActionQueue($tenantId)->count();

        // Eligible opportunities without drafts: ready_to_draft or review_existing_draft (specific_event/seasonal_prompt only)
        $canGenerateDraft = (clone $base)
            ->where(function (Builder $q): void {
                $q->where('owner_action_v2', 'ready_to_draft')
                    ->orWhere(function (Builder $q2): void {
                        $q2->where('owner_action_v2', 'review_existing_draft')
                            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt']);
                    });
            })
            ->whereDoesntHave('suggestions')
            ->count();

        return [
            'ready_events' => $readyEvents,
            'review_drafts' => $cleanReviewDrafts,
            'drafts_needing_source_check' => $sourceDraftCheck,
            'event_sources' => $chooseEvent,
            'hidden' => $hidden,
            'drafts' => $drafts,
            'action_queue' => $actionQueue,
            'can_generate_draft' => $canGenerateDraft,
        ];
    }

    public function getActionQueueIds(int $tenantId): array
    {
        return $this->getActionQueue($tenantId)->pluck('id')->toArray();
    }

    public function getDefaultQueue(int $tenantId): Collection
    {
        return $this->getActionQueue($tenantId);
    }

    public function scopeActionQueue(Builder $query, int $tenantId): Builder
    {
        $ids = $this->getActionQueueIds($tenantId);
        if ($ids === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', $ids);
    }
}
