<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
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

        $ideas = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->active()
            ->get();

        if ($ideas->isEmpty()) {
            return true;
        }

        return $ideas->contains(fn (ContentIdea $idea): bool => $idea->prompt_version !== ContentOpportunityIntelligenceEngine::PROMPT_VERSION
            || $idea->context_fingerprint !== $fingerprint);
    }
}
