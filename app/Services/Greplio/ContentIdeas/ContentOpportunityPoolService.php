<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use App\Models\ContentIdeaRefreshState;
use App\Models\Location;
use App\Models\Tenant;

/**
 * Step 29A — when the Content Ideas pool is missing, stale or switched off.
 *
 * "Stale" means the grounded inputs changed, the prompt version changed, or the
 * location has no active idea left. Nothing here calls a provider: the service
 * only tells the async job which locations need a refresh.
 */
class ContentOpportunityPoolService
{
    public function __construct(
        private readonly ContentOpportunityFactsBuilder $facts,
    ) {}

    /**
     * The Content Ideas workflow is the canonical customer experience; when it
     * is off the legacy Suggestions page returns (rollback only).
     */
    public function enabled(): bool
    {
        return (bool) config('services.greplio.content_ideas.enabled', true);
    }

    /**
     * @return array<int, int>
     */
    public function staleLocationIds(Tenant $tenant, ?int $locationId = null): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when($locationId !== null, fn ($query) => $query->whereKey($locationId))
            ->orderBy('id')
            ->get();

        $stale = [];

        foreach ($locations as $location) {
            if ($this->locationIsStale($location)) {
                $stale[] = (int) $location->id;
            }
        }

        return $stale;
    }

    public function locationIsStale(Location $location): bool
    {
        $fingerprint = $this->facts->build($location)['fingerprint'];

        return ! $this->poolIsCurrent($location, $fingerprint);
    }

    /**
     * The stored ideas still answer the question for today's grounded inputs.
     *
     * A location that legitimately has nothing worth publishing (MONITORING)
     * keeps the fingerprint of the analysis that decided that, so an unchanged
     * context is not re-generated every day.
     */
    public function poolIsCurrent(Location $location, string $fingerprint): bool
    {
        $ideas = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->active()
            ->get();

        if ($ideas->isEmpty()) {
            $state = ContentIdeaRefreshState::query()->where('location_id', $location->id)->first();

            if ($state === null) {
                return false;
            }

            if ($state->status === ContentIdeaRefreshState::STATUS_MONITORING
                && $state->context_fingerprint === $fingerprint) {
                return true;
            }

            /*
             * Step 46 — failure-storm guard. A recent truthful FAILED analysis
             * for the SAME unchanged source fingerprint is not "due" yet: the
             * scheduler must not re-dispatch the same work every run while the
             * provider is degraded. An unchanged context is retried after the
             * cooldown, or immediately when the source context actually changes.
             */
            if ($state->status === ContentIdeaRefreshState::STATUS_FAILED
                && $state->context_fingerprint === $fingerprint
                && $state->decided_at !== null) {
                $cooldownHours = max(1, (int) config('services.greplio.content_ideas_failure_cooldown_hours', 6));

                return $state->decided_at->gt(now()->subHours($cooldownHours));
            }

            return false;
        }

        return $ideas->every(fn (ContentIdea $idea): bool => $idea->prompt_version === ContentOpportunityIntelligenceEngine::PROMPT_VERSION
            && $idea->context_fingerprint === $fingerprint);
    }

    /**
     * Record the outcome of a completed analysis: an empty pool is remembered
     * as an intentional MONITORING decision, never as a missing pool.
     */
    public function markAnalyzed(Location $location, string $fingerprint): void
    {
        $hasActive = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->active()
            ->exists();

        ContentIdeaRefreshState::record(
            $location,
            $hasActive ? ContentIdeaRefreshState::STATUS_REFRESHED : ContentIdeaRefreshState::STATUS_MONITORING,
            ContentOpportunityIntelligenceEngine::PROMPT_VERSION,
            $fingerprint,
        );
    }

    /**
     * Step 34B — never let a stale opportunity present itself as current
     * forever. An active idea whose grounded context changed and which has not
     * been refreshed inside the grace window is retired as stale context; the
     * scheduled refresh then re-decides from current facts.
     */
    public function suppressOverdue(Tenant $tenant, int $graceDays = 14): int
    {
        $cutoff = now()->subDays(max(1, $graceDays));
        $suppressed = 0;

        foreach (Location::query()->where('tenant_id', $tenant->id)->orderBy('id')->get() as $location) {
            $fingerprint = $this->facts->build($location)['fingerprint'];

            $overdue = ContentIdea::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->whereIn('status', ContentIdea::ACTIVE_STATUSES)
                ->where('origin', ContentIdea::ORIGIN_GREPLIO)
                ->get()
                ->filter(function (ContentIdea $idea) use ($fingerprint, $cutoff): bool {
                    if ($idea->context_fingerprint === $fingerprint) {
                        return false;
                    }

                    $refreshed = $idea->last_refreshed_at ?? $idea->updated_at;

                    return $refreshed === null || $refreshed->lessThanOrEqualTo($cutoff);
                });

            if ($overdue->isEmpty()) {
                continue;
            }

            foreach ($overdue as $idea) {
                $idea->forceFill([
                    'status' => ContentIdea::STATUS_RETIRED,
                    'retired_at' => now(),
                    'retired_reason' => 'stale_context',
                ])->save();

                $suppressed++;
            }

            app(ContentOpportunityMaterializer::class)->promoteNextIdea($overdue->first());
        }

        return $suppressed;
    }
}
