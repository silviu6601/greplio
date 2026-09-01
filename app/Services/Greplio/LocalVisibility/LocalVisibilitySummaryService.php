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
use App\Services\Greplio\Competitive\CompetitiveGrowthIntelligenceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 4A.2 — read-only Local Visibility page summary.
 *
 * Pure database aggregation: zero provider calls, zero AI calls, zero
 * writes. Positions are shown exactly as measured (sampled local Google
 * search observations with their origin), never as "your exact ranking".
 * Near-premises and market-reference observations are exposed separately
 * and never averaged into a hidden composite. Trends compare only
 * like-for-like snapshots (same term, same origin role + type) and
 * otherwise report INSUFFICIENT_HISTORY.
 */
class LocalVisibilitySummaryService
{
    public const TREND_UP = LocalVisibilityEvidenceService::TREND_UP;

    public const TREND_DOWN = LocalVisibilityEvidenceService::TREND_DOWN;

    public const TREND_UNCHANGED = LocalVisibilityEvidenceService::TREND_UNCHANGED;

    public const TREND_INSUFFICIENT_HISTORY = LocalVisibilityEvidenceService::TREND_INSUFFICIENT_HISTORY;

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly LocationVisibilityTermService $termService,
        private readonly LocalVisibilityEvidenceService $evidenceService,
        private readonly LocalVisibilityManagerDecisionService $managerDecision,
        private readonly LocalVisibilityManagerAnalysisService $managerAnalysis,
        private readonly LocalVisibilityActionBridgeService $actionBridge,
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
        $nearTracked = 0;
        $nearFound = 0;
        $nearPositions = [];
        $marketTracked = 0;
        $marketFound = 0;
        $marketPositions = [];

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
                if (in_array($row['near_status'], [
                    LocationVisibilitySnapshot::STATUS_SUCCESS,
                    LocationVisibilitySnapshot::STATUS_EMPTY,
                ], true)) {
                    $nearTracked++;
                }
                if ($row['near_found'] === true) {
                    $nearFound++;
                    $nearPositions[] = (int) $row['near_position'];
                }
                if (in_array($row['market_status'], [
                    LocationVisibilitySnapshot::STATUS_SUCCESS,
                    LocationVisibilitySnapshot::STATUS_EMPTY,
                ], true)) {
                    $marketTracked++;
                }
                if ($row['market_found'] === true) {
                    $marketFound++;
                    $marketPositions[] = (int) $row['market_position'];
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
            'near_premises_tracked' => $nearTracked,
            'near_premises_found' => $nearFound,
            'near_premises_avg_position' => $nearPositions === []
                ? null
                : round(array_sum($nearPositions) / count($nearPositions), 1),
            'market_reference_tracked' => $marketTracked,
            'market_reference_found' => $marketFound,
            'market_reference_avg_position' => $marketPositions === []
                ? null
                : round(array_sum($marketPositions) / count($marketPositions), 1),
            'rows' => $rows,
            'competitors' => array_slice($competitors, 0, 5),
            'competitive_growth' => app(CompetitiveGrowthIntelligenceService::class)->portfolioOpportunities(
                $tenant,
                $locationIds->map(fn (int|string $id): int => (int) $id)->values()->all(),
            ),
            'tracked_terms_by_location' => $locations
                ->mapWithKeys(fn (Location $location): array => [
                    (int) $location->id => $this->termService->activeTerms($location)->pluck('term')->values()->all(),
                ])
                ->all(),
            'manager' => $this->managerWithAi($tenant, $user, $locationIds),
        ];
    }

    /**
     * @param  Collection<int, int|string>  $locationIds
     * @return array<string, mixed>
     */
    private function managerWithAi(Tenant $tenant, User $user, Collection $locationIds): array
    {
        $brief = $this->managerDecision->briefFor(
            $tenant,
            $user,
            $locationIds->map(fn (int|string $id): int => (int) $id)->values()->all(),
        );

        $brief['decisions'] = $this->managerAnalysis
            ->attachToDecisions(collect($brief['decisions']))
            ->pipe(fn (Collection $decisions): Collection => $this->actionBridge->attachToDecisions($decisions))
            ->all();

        return $brief;
    }

    /**
     * @return array<string, mixed>
     */
    private function termRow(Location $location, LocationVisibilityTerm $term): array
    {
        $nearSnapshot = $this->evidenceService->latestSnapshot($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $marketSnapshot = $this->evidenceService->latestSnapshot($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE);
        $gap = $this->evidenceService->positionGap($location, $term);
        $latest = $this->mostRecent($nearSnapshot, $marketSnapshot);
        $near = $this->originCell($location, $term, $nearSnapshot);
        $market = $this->originCell($location, $term, $marketSnapshot);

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
                'near_status' => null,
                'near_found' => null,
                'near_position' => null,
                'near_origin_label' => null,
                'near_last_checked' => null,
                'near_trend' => self::TREND_INSUFFICIENT_HISTORY,
                'market_status' => null,
                'market_found' => null,
                'market_position' => null,
                'market_origin_label' => null,
                'market_last_checked' => null,
                'market_trend' => self::TREND_INSUFFICIENT_HISTORY,
                'position_gap' => null,
                'gap_state' => 'insufficient_data',
                'state' => LocalVisibilityEvidenceService::STATE_INSUFFICIENT_DATA,
            ];
        }

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'search' => (string) $term->term,
            'intent_class' => is_array($term->metadata) ? ($term->metadata['intent_class'] ?? null) : null,
            'has_snapshot' => true,
            'observed_position' => $near['position'],
            'found' => $near['found'] === true,
            'origin_label' => $near['origin_label'],
            'last_checked' => $near['last_checked'],
            'trend' => $this->trendFor($location, $term, $latest),
            'near_status' => $near['status'],
            'near_found' => $near['found'],
            'near_position' => $near['position'],
            'near_origin_label' => $near['origin_label'],
            'near_last_checked' => $near['last_checked'],
            'near_trend' => $near['trend'],
            'market_status' => $market['status'],
            'market_found' => $market['found'],
            'market_position' => $market['position'],
            'market_origin_label' => $market['origin_label'],
            'market_last_checked' => $market['last_checked'],
            'market_trend' => $market['trend'],
            'position_gap' => $gap['position_gap'],
            'gap_state' => $this->gapState($gap, $near, $market),
            'state' => (string) $gap['state'],
        ];
    }

    /**
     * @param  array<string, mixed>  $gap
     * @param  array<string, mixed>  $near
     * @param  array<string, mixed>  $market
     */
    private function gapState(array $gap, array $near, array $market): string
    {
        if ($gap['position_gap'] !== null) {
            return 'numeric';
        }

        if ($gap['state'] === LocalVisibilityEvidenceService::STATE_MEASUREMENT_FAILED) {
            return 'measurement_failed';
        }

        if ($gap['state'] === LocalVisibilityEvidenceService::STATE_NOT_FOUND_MARKET) {
            return 'market_not_found';
        }

        if ($gap['state'] === LocalVisibilityEvidenceService::STATE_NOT_FOUND_NEAR) {
            return 'near_not_found';
        }

        if ($gap['state'] === LocalVisibilityEvidenceService::STATE_NOT_FOUND_BOTH) {
            return 'not_found_both';
        }

        return 'insufficient_data';
    }

    /**
     * @return array{
     *     status: ?string,
     *     found: ?bool,
     *     position: ?int,
     *     origin_label: ?string,
     *     last_checked: ?string,
     *     trend: string
     * }
     */
    private function originCell(Location $location, LocationVisibilityTerm $term, ?LocationVisibilitySnapshot $snapshot): array
    {
        if ($snapshot === null) {
            return [
                'status' => null,
                'found' => null,
                'position' => null,
                'origin_label' => null,
                'last_checked' => null,
                'trend' => self::TREND_INSUFFICIENT_HISTORY,
            ];
        }

        $role = (string) ($snapshot->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $type = (string) ($snapshot->metadata['origin_type'] ?? LocalVisibilityOrigin::TYPE_COORDINATE);
        $observed = in_array($snapshot->status, [
            LocationVisibilitySnapshot::STATUS_SUCCESS,
            LocationVisibilitySnapshot::STATUS_EMPTY,
        ], true);

        return [
            'status' => (string) $snapshot->status,
            'found' => $observed ? (bool) $snapshot->target_found : null,
            'position' => $observed && $snapshot->target_found ? (int) $snapshot->target_position : null,
            'origin_label' => $this->originLabel($snapshot),
            'last_checked' => $snapshot->searched_at === null
                ? null
                : Carbon::parse($snapshot->searched_at)->toDateTimeString(),
            'trend' => $this->evidenceService->trendFor($location, $term, $role, $type),
        ];
    }

    private function trendFor(Location $location, LocationVisibilityTerm $term, LocationVisibilitySnapshot $latest): string
    {
        $role = (string) ($latest->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $type = (string) ($latest->metadata['origin_type'] ?? LocalVisibilityOrigin::TYPE_COORDINATE);

        return $this->evidenceService->trendFor($location, $term, $role, $type);
    }

    private function mostRecent(?LocationVisibilitySnapshot $near, ?LocationVisibilitySnapshot $market): ?LocationVisibilitySnapshot
    {
        if ($near === null) {
            return $market;
        }

        if ($market === null) {
            return $near;
        }

        if ($market->searched_at === null) {
            return $near;
        }

        if ($near->searched_at === null || Carbon::parse($market->searched_at)->gte(Carbon::parse($near->searched_at))) {
            return $market;
        }

        return $near;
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
                'appears_across' => (int) $row['active_query_origin_pairs_seen'],
                'origins' => (int) $row['origin_cooccurrence_count'],
                'tracked_terms' => $terms->count(),
                'near_presence' => (int) $row['current_terms_seen_near'],
                'market_presence' => (int) $row['current_terms_seen_market'],
                'seen_anywhere' => (int) $row['current_terms_seen_anywhere'],
                'historical_observations' => (int) $row['historical_observations'],
                'near_best_position' => $row['near_best_position'] !== null ? (int) $row['near_best_position'] : null,
                'market_best_position' => $row['market_best_position'] !== null ? (int) $row['market_best_position'] : null,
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
