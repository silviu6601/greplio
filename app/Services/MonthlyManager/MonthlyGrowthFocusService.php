<?php

namespace App\Services\MonthlyManager;

use App\Models\GrowthOpportunity;
use App\Models\Location;
use Illuminate\Support\Collection;

/**
 * One principal monthly service focus for a managed location.
 *
 * The choice is deterministic from persisted opportunities, confirmed service
 * knowledge and owner decisions. AI is reserved for explaining the already
 * selected focus, never for changing the ranking or inventing demand. When no
 * opportunity has enough evidence, the service returns an honest no-action
 * outcome instead of manufacturing activity.
 */
class MonthlyGrowthFocusService
{
    /**
     * @return array<string, mixed>
     */
    public function focus(Location $location): array
    {
        $opportunities = $this->eligibleOpportunities($location);
        $selected = $opportunities->first();

        if (! $selected instanceof GrowthOpportunity) {
            return [
                'selected' => null,
                'no_action' => true,
                'reason' => $this->noActionReason($location, $opportunities),
                'alternatives' => [],
            ];
        }

        return [
            'selected' => $this->chain($selected),
            'no_action' => false,
            'reason' => null,
            'alternatives' => $opportunities->slice(1, 2)->map(fn (GrowthOpportunity $row): array => $this->chain($row))->values()->all(),
        ];
    }

    /**
     * @return Collection<int, GrowthOpportunity>
     */
    private function eligibleOpportunities(Location $location): Collection
    {
        $declined = $location->growthOpportunityDecisions()
            ->where('decision', 'no')
            ->whereNull('superseded_at')
            ->pluck('subject_key')
            ->filter()
            ->all();

        return $location->growthOpportunities()
            ->whereNull('superseded_at')
            ->whereNotNull('evidence_fingerprint')
            ->get()
            ->reject(fn (GrowthOpportunity $row): bool => in_array($row->opportunity_key, $declined, true)
                || in_array($row->offering, $declined, true))
            ->filter(fn (GrowthOpportunity $row): bool => filled($row->recommended_improvement)
                || filled($row->future_action))
            ->sortByDesc(fn (GrowthOpportunity $row): float => (float) $row->score)
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function chain(GrowthOpportunity $opportunity): array
    {
        return [
            'opportunity_key' => (string) $opportunity->opportunity_key,
            'offering' => (string) ($opportunity->offering ?? ''),
            'title' => (string) ($opportunity->title ?? ''),
            'why_it_matters' => (string) ($opportunity->why_it_matters ?? ''),
            'keyword_cluster' => (array) ($opportunity->keyword_cluster ?? []),
            'score' => (float) $opportunity->score,
            'score_breakdown' => (array) ($opportunity->score_breakdown ?? []),
            'confidence' => (int) ($opportunity->confidence ?? 0),
            'evidence' => (array) ($opportunity->evidence ?? []),
            'recommended_improvement' => (string) ($opportunity->recommended_improvement ?? ''),
            'success_measurement' => (array) ($opportunity->success_measurement ?? []),
            'lifecycle_state' => (string) ($opportunity->lifecycle_state ?? ''),
        ];
    }

    /**
     * @param  Collection<int, GrowthOpportunity>  $opportunities
     */
    private function noActionReason(Location $location, Collection $opportunities): string
    {
        if ($location->growthOpportunities()->whereNull('superseded_at')->count() === 0) {
            return 'Greplio has no retained growth opportunities for this location yet.';
        }

        if ($opportunities->isNotEmpty()) {
            return 'No retained opportunity currently has enough evidence to justify a monthly service focus.';
        }

        return 'The remaining opportunities were declined or are awaiting owner confirmation, so no focus is being proposed.';
    }
}
