<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\LocationStatus;
use App\Dto\LocalVisibilityOrigin;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 4A.1 — read-only Local Visibility page summary.
 *
 * Pure database aggregation: zero provider calls, zero AI calls, zero
 * writes. Positions are shown exactly as measured (sampled local Google
 * search observations with their origin), never as "your exact ranking".
 * Trends compare only like-for-like snapshots (same term, same origin
 * role + type) and otherwise report INSUFFICIENT_HISTORY.
 */
class LocalVisibilitySummaryService
{
    public const TREND_UP = 'up';

    public const TREND_DOWN = 'down';

    public const TREND_UNCHANGED = 'unchanged';

    public const TREND_INSUFFICIENT_HISTORY = 'insufficient_history';

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly LocationVisibilityTermService $termService,
        private readonly LocalVisibilityEvidenceService $evidenceService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Tenant $tenant, User $user): array
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant);

        /** @var Collection<int, Location> $locations */
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        $rows = [];
        $competitors = [];
        $measured = false;
        $trackedSearches = 0;
        $foundSearches = 0;
        $positionValues = [];

        foreach ($locations as $location) {
            $terms = $this->termService->activeTerms($location);
            $trackedSearches += $terms->count();

            foreach ($terms as $term) {
                $row = $this->termRow($location, $term);
                if ($row['has_snapshot']) {
                    $measured = true;
                }
                if ($row['observed_position'] !== null) {
                    $foundSearches++;
                    $positionValues[] = $row['observed_position'];
                }
                $rows[] = $row;
            }

            if ($terms->isNotEmpty()) {
                $competitors = array_merge(
                    $competitors,
                    $this->competitorRows($location, $terms),
                );
            }
        }

        $averagePosition = $positionValues === []
            ? null
            : round(array_sum($positionValues) / count($positionValues), 1);

        return [
            'measured' => $measured,
            'locations_measured' => $locations->filter(function (Location $location): bool {
                return LocationVisibilitySnapshot::query()
                    ->where('tenant_id', $location->tenant_id)
                    ->where('location_id', $location->id)
                    ->exists();
            })->count(),
            'locations_total' => $locations->count(),
            'tracked_searches' => $trackedSearches,
            'found_searches' => $foundSearches,
            'average_observed_position' => $averagePosition,
            'rows' => $rows,
            'competitors' => array_slice($competitors, 0, 5),
            'tracked_terms_by_location' => $locations
                ->mapWithKeys(fn (Location $location): array => [
                    (int) $location->id => $this->termService->activeTerms($location)->pluck('term')->values()->all(),
                ])
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function termRow(Location $location, LocationVisibilityTerm $term): array
    {
        $latest = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->latest('searched_at')
            ->first();

        if ($latest === null) {
            return [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'search' => (string) $term->term,
                'intent_class' => is_array($term->metadata) ? ($term->metadata['intent_class'] ?? null) : null,
                'has_snapshot' => false,
                'observed_position' => null,
                'found' => false,
                'origin_label' => null,
                'last_checked' => null,
                'trend' => self::TREND_INSUFFICIENT_HISTORY,
            ];
        }

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'search' => (string) $term->term,
            'intent_class' => is_array($term->metadata) ? ($term->metadata['intent_class'] ?? null) : null,
            'has_snapshot' => true,
            'observed_position' => $latest->target_found ? (int) $latest->target_position : null,
            'found' => (bool) $latest->target_found,
            'origin_label' => $this->originLabel($latest),
            'last_checked' => $latest->searched_at === null
                ? null
                : Carbon::parse($latest->searched_at)->toDateTimeString(),
            'trend' => $this->trendFor($location, $term, $latest),
        ];
    }

    private function trendFor(Location $location, LocationVisibilityTerm $term, LocationVisibilitySnapshot $latest): string
    {
        $role = (string) ($latest->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $type = (string) ($latest->metadata['origin_type'] ?? LocalVisibilityOrigin::TYPE_COORDINATE);

        $previous = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where(function ($query) use ($role, $type): void {
                $query->where(function ($origin) use ($role, $type): void {
                    $origin->where('metadata->origin_role', $role)
                        ->where('metadata->origin_type', $type);
                });

                // Step 4A-era snapshots carry no origin metadata; they are
                // near-premises coordinate evidence by documented default.
                if ($role === LocalVisibilityOrigin::ROLE_NEAR_PREMISES) {
                    $query->orWhere(function ($legacy): void {
                        $legacy->whereNull('metadata->origin_role')
                            ->whereNull('metadata->origin_type');
                    });
                }
            })
            ->where('searched_at', '<', $latest->searched_at)
            ->latest('searched_at')
            ->first();

        if ($previous === null || ! $latest->target_found || ! $previous->target_found) {
            return self::TREND_INSUFFICIENT_HISTORY;
        }

        $latestPosition = (int) $latest->target_position;
        $previousPosition = (int) $previous->target_position;

        if ($latestPosition < $previousPosition) {
            return self::TREND_UP;
        }

        if ($latestPosition > $previousPosition) {
            return self::TREND_DOWN;
        }

        return self::TREND_UNCHANGED;
    }

    private function originLabel(LocationVisibilitySnapshot $snapshot): ?string
    {
        $metadata = is_array($snapshot->metadata) ? $snapshot->metadata : [];
        $label = $metadata['origin_label'] ?? null;

        return is_string($label) && filled($label) ? $label : $snapshot->search_origin_label;
    }

    /**
     * @param  Collection<int, LocationVisibilityTerm>  $terms
     * @return array<int, array<string, mixed>>
     */
    private function competitorRows(Location $location, Collection $terms): array
    {
        return $this->evidenceService
            ->competitorCandidates($location, $terms)
            ->map(fn (array $row): array => [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'business_name' => (string) $row['business_name'],
                'appears_across' => (int) $row['term_cooccurrence_count'],
                'origins' => (int) $row['origin_cooccurrence_count'],
                'best_position' => (int) $row['best_position'],
                'worst_position' => (int) $row['worst_position'],
                'rating_value' => $row['rating_value'] !== null ? (float) $row['rating_value'] : null,
                'votes_count' => $row['votes_count'] !== null ? (int) $row['votes_count'] : null,
                'evidence_strength' => (string) $row['evidence_strength'],
            ])
            ->values()
            ->all();
    }
}
