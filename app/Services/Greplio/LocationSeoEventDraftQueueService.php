<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoEventOpportunity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * V2 draft-first queue service.
 *
 * Transforms raw event-opportunity rows into user-facing draft-review rows.
 * The user sees drafts organized by review priority, not raw data.
 */
class LocationSeoEventDraftQueueService
{
    private const DEFAULT_QUEUE_CAP = 25;

    public const QUEUE_BUCKET_DRAFT_READY = 'draft_ready';

    public const QUEUE_BUCKET_NEEDS_SOURCE_CHECK = 'needs_source_check';

    public const QUEUE_BUCKET_CAN_GENERATE = 'can_generate';

    public const QUEUE_BUCKET_HIDDEN = 'hidden';

    /**
     * Get default queue IDs for the table's default filter (lightweight, capped).
     *
     * Returns at most DEFAULT_QUEUE_CAP IDs using query-scoped selection.
     * Does NOT load full models or eager relations.
     */
    public function getDefaultQueueIds(int $tenantId): array
    {
        $draftReadyIds = $this->baseIdQuery($tenantId)
            ->whereIn('owner_action_v2', ['ready_to_draft', 'review_existing_draft'])
            ->whereHas('suggestions')
            ->where(function (Builder $q): void {
                $q->where('event_record_type', '!=', 'event_source_page')
                    ->orWhereNull('event_record_type');
            })
            ->orderByDesc('business_fit_score')
            ->limit(self::DEFAULT_QUEUE_CAP)
            ->pluck('id')
            ->toArray();

        $remaining = self::DEFAULT_QUEUE_CAP - count($draftReadyIds);

        $needsSourceCheckIds = [];
        if ($remaining > 0) {
            $needsSourceCheckIds = $this->baseIdQuery($tenantId)
                ->where('owner_action_v2', 'source_draft_needs_verification')
                ->whereHas('suggestions')
                ->orderByDesc('business_fit_score')
                ->limit($remaining)
                ->pluck('id')
                ->toArray();
        }

        $ids = array_merge($draftReadyIds, $needsSourceCheckIds);

        if ($ids === []) {
            return $this->baseIdQuery($tenantId)
                ->where(function (Builder $q): void {
                    $q->where('owner_action_v2', 'ready_to_draft')
                        ->orWhere(function (Builder $q2): void {
                            $q2->where('owner_action_v2', 'review_existing_draft')
                                ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt']);
                        });
                })
                ->whereDoesntHave('suggestions')
                ->orderByDesc('business_fit_score')
                ->limit(self::DEFAULT_QUEUE_CAP)
                ->pluck('id')
                ->toArray();
        }

        return $ids;
    }

    /**
     * Lightweight ID-only queries for filter closures (no eager loading).
     */
    public function idsForDraftReady(int $tenantId, int $cap = 200): array
    {
        return $this->baseIdQuery($tenantId)
            ->whereIn('owner_action_v2', ['ready_to_draft', 'review_existing_draft'])
            ->whereHas('suggestions')
            ->where(function (Builder $q): void {
                $q->where('event_record_type', '!=', 'event_source_page')
                    ->orWhereNull('event_record_type');
            })
            ->orderByDesc('business_fit_score')
            ->limit($cap)
            ->pluck('id')
            ->toArray();
    }

    public function idsForNeedsSourceCheck(int $tenantId, int $cap = 200): array
    {
        return $this->baseIdQuery($tenantId)
            ->where('owner_action_v2', 'source_draft_needs_verification')
            ->whereHas('suggestions')
            ->orderByDesc('business_fit_score')
            ->limit($cap)
            ->pluck('id')
            ->toArray();
    }

    public function idsForCanGenerate(int $tenantId, int $cap = 200): array
    {
        return $this->baseIdQuery($tenantId)
            ->where(function (Builder $q): void {
                $q->where('owner_action_v2', 'ready_to_draft')
                    ->orWhere(function (Builder $q2): void {
                        $q2->where('owner_action_v2', 'review_existing_draft')
                            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt']);
                    });
            })
            ->whereDoesntHave('suggestions')
            ->orderByDesc('business_fit_score')
            ->limit($cap)
            ->pluck('id')
            ->toArray();
    }

    public function idsForHidden(int $tenantId, int $cap = 200): array
    {
        return $this->baseIdQuery($tenantId)
            ->whereIn('owner_action_v2', ['skip', 'historical'])
            ->orderByDesc('business_fit_score')
            ->limit($cap)
            ->pluck('id')
            ->toArray();
    }

    /**
     * Get the V2 default queue — drafts the user should see first.
     *
     * Priority:
     * 1. draft_ready rows (clean drafts ready for review)
     * 2. needs_source_check rows (source-page drafts needing verification)
     *
     * Only falls back to can_generate if no drafts exist at all.
     */
    public function getDefaultQueue(int $tenantId): Collection
    {
        $draftReady = $this->getDraftReady($tenantId);
        $needsSourceCheck = $this->getNeedsSourceCheck($tenantId);

        if ($draftReady->isNotEmpty() || $needsSourceCheck->isNotEmpty()) {
            return $draftReady->merge($needsSourceCheck);
        }

        return $this->getCanGenerate($tenantId);
    }

    /**
     * Drafts ready for review: clean drafts from specific_event/seasonal_prompt.
     */
    public function getDraftReady(int $tenantId): Collection
    {
        return $this->baseQuery($tenantId)
            ->whereIn('owner_action_v2', ['ready_to_draft', 'review_existing_draft'])
            ->whereHas('suggestions')
            ->where(function (Builder $q): void {
                $q->where('event_record_type', '!=', 'event_source_page')
                    ->orWhereNull('event_record_type');
            })
            ->orderByDesc('business_fit_score')
            ->get();
    }

    /**
     * Drafts needing source check: source-page drafts that require verification.
     */
    public function getNeedsSourceCheck(int $tenantId): Collection
    {
        return $this->baseQuery($tenantId)
            ->where('owner_action_v2', 'source_draft_needs_verification')
            ->whereHas('suggestions')
            ->orderByDesc('business_fit_score')
            ->get();
    }

    /**
     * Opportunities where a draft can be generated (no draft exists yet).
     */
    public function getCanGenerate(int $tenantId): Collection
    {
        return $this->baseQuery($tenantId)
            ->where(function (Builder $q): void {
                $q->where('owner_action_v2', 'ready_to_draft')
                    ->orWhere(function (Builder $q2): void {
                        $q2->where('owner_action_v2', 'review_existing_draft')
                            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt']);
                    });
            })
            ->whereDoesntHave('suggestions')
            ->orderByDesc('business_fit_score')
            ->get();
    }

    /**
     * Hidden rows: skip, historical, or otherwise not suitable.
     */
    public function getHidden(int $tenantId): Collection
    {
        return $this->baseQuery($tenantId)
            ->whereIn('owner_action_v2', ['skip', 'historical'])
            ->orderByDesc('business_fit_score')
            ->get();
    }

    /**
     * All rows (all buckets) for the "All" filter.
     */
    public function getAll(int $tenantId): Collection
    {
        return $this->baseQuery($tenantId)
            ->orderByDesc('business_fit_score')
            ->get();
    }

    /**
     * Base query scoped to just the ID column (no eager loading, fast).
     */
    private function baseIdQuery(int $tenantId): Builder
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->select('id');
    }

    /**
     * Summary counts for the widget cards.
     */
    public function summary(int $tenantId): array
    {
        $base = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true);

        $draftReady = (clone $base)
            ->whereIn('owner_action_v2', ['ready_to_draft', 'review_existing_draft'])
            ->whereHas('suggestions')
            ->where(function (Builder $q): void {
                $q->where('event_record_type', '!=', 'event_source_page')
                    ->orWhereNull('event_record_type');
            })
            ->count();

        $needsSourceCheck = (clone $base)
            ->where('owner_action_v2', 'source_draft_needs_verification')
            ->whereHas('suggestions')
            ->count();

        $canGenerate = (clone $base)
            ->where(function (Builder $q): void {
                $q->where('owner_action_v2', 'ready_to_draft')
                    ->orWhere(function (Builder $q2): void {
                        $q2->where('owner_action_v2', 'review_existing_draft')
                            ->whereIn('event_record_type', ['specific_event', 'seasonal_prompt']);
                    });
            })
            ->whereDoesntHave('suggestions')
            ->count();

        $hidden = (clone $base)
            ->whereIn('owner_action_v2', ['skip', 'historical'])
            ->count();

        $defaultVisible = $draftReady + $needsSourceCheck;
        if ($defaultVisible === 0) {
            $defaultVisible = $canGenerate;
        }

        return [
            'draft_ready' => $draftReady,
            'needs_source_check' => $needsSourceCheck,
            'can_generate' => $canGenerate,
            'hidden' => $hidden,
            'default_visible' => min($defaultVisible, self::DEFAULT_QUEUE_CAP),
            'default_visible_total' => $defaultVisible,
            'default_queue_cap' => self::DEFAULT_QUEUE_CAP,
        ];
    }

    /**
     * Transform an opportunity into a user-facing draft row.
     */
    public function toDraftRow(LocationSeoEventOpportunity $opportunity): array
    {
        $draft = $opportunity->suggestions->first();
        $isSourcePage = $opportunity->event_record_type === 'event_source_page';
        $needsSourceCheck = $isSourcePage || $opportunity->owner_action_v2 === 'source_draft_needs_verification';
        $brandVoiceBusinessType = data_get($draft?->metadata, 'brand_voice_business_type')
            ?? $opportunity->tenant?->industryOnboardingSetting?->industry
            ?? 'other';
        $brandVoiceTone = data_get($draft?->metadata, 'brand_voice_tone')
            ?? $opportunity->tenant?->brandVoiceSetting?->tone;

        $queueBucket = match (true) {
            in_array($opportunity->owner_action_v2, ['skip', 'historical'], true) => self::QUEUE_BUCKET_HIDDEN,
            $needsSourceCheck && $draft !== null => self::QUEUE_BUCKET_NEEDS_SOURCE_CHECK,
            $draft !== null => self::QUEUE_BUCKET_DRAFT_READY,
            default => self::QUEUE_BUCKET_CAN_GENERATE,
        };

        $draftExcerpt = null;
        if ($draft !== null) {
            $draftExcerpt = Str::limit(
                (string) ($draft->suggested_post_short_text ?? $draft->suggested_post_text ?? ''),
                120
            );
        }

        $whyThisFits = $isSourcePage
            ? __('This source page covers local events in your area — useful for local post context.')
            : __('This event is relevant to local customers and fits your business audience.');

        $whatToVerify = $isSourcePage
            ? __('Confirm one event/date from the source before publishing. Do not claim a specific event unless verified.')
            : __('Confirm event details and business fit before publishing.');

        $sourceWarning = $isSourcePage
            ? __('This is a source page listing multiple events — verify specific details before publishing.')
            : null;

        $recommendedNextAction = match ($queueBucket) {
            self::QUEUE_BUCKET_DRAFT_READY => __('Review draft, then copy and publish manually.'),
            self::QUEUE_BUCKET_NEEDS_SOURCE_CHECK => __('Open source, verify event details, then copy draft and publish manually.'),
            self::QUEUE_BUCKET_CAN_GENERATE => __('Generate a draft to review.'),
            self::QUEUE_BUCKET_HIDDEN => null,
            default => null,
        };

        $hiddenReason = match ($opportunity->owner_action_v2) {
            'skip' => __('Marked as not suitable'),
            'historical' => __('Historical / past event'),
            default => null,
        };

        return [
            'location_id' => $opportunity->location_id,
            'location_name' => $opportunity->location?->name,
            'opportunity_id' => $opportunity->id,
            'latest_draft_id' => $draft?->id,
            'draft_status' => $draft?->status,
            'queue_bucket' => $queueBucket,
            'queue_priority' => $opportunity->business_fit_score ?? 0,
            'suggested_post_excerpt' => $draftExcerpt,
            'suggested_post_text' => $draft?->suggested_post_text,
            'suggested_short_text' => $draft?->suggested_post_short_text,
            'suggested_cta' => $draft?->suggested_cta,
            'suggested_photo_brief' => $draft?->suggested_photo_brief,
            'source_title' => $opportunity->title,
            'source_url' => $opportunity->source_url,
            'source_domain' => $opportunity->source_domain,
            'source_type_label' => $isSourcePage ? __('Event source page') : __('Specific event / seasonal'),
            'source_warning' => $sourceWarning,
            'needs_source_check' => $needsSourceCheck,
            'verify_before_publishing' => true,
            'brand_voice_business_type' => $brandVoiceBusinessType,
            'brand_voice_tone' => $brandVoiceTone,
            'why_this_fits' => $whyThisFits,
            'what_to_verify' => $whatToVerify,
            'recommended_next_action' => $recommendedNextAction,
            'hidden_reason' => $hiddenReason,
        ];
    }

    /**
     * Base query with common scoping.
     */
    private function baseQuery(int $tenantId): Builder
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->with(['location', 'suggestions', 'tenant.brandVoiceSetting', 'tenant.industryOnboardingSetting']);
    }
}
