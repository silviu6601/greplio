<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Competitor and service-gap intelligence.
 *
 * Deterministic code owns identity, ownership, observation counts, shares and
 * arithmetic. The Admin AI Brain interprets commercial relevance: whether a
 * customer could realistically choose one business instead of another. The AI
 * may abstain and never changes a measured fact.
 */
class CompetitorIntelligenceService
{
    public const FEATURE = 'competitor_intelligence';

    public const PROMPT = 'competitor_interpretation';

    public const RULES_VERSION = 'competitor-v3';

    public const RELATIONSHIPS = ['direct', 'service_specific', 'search_result', 'branch', 'internal', 'co_located'];

    public const OWNERSHIPS = ['audited', 'other_location', 'same_brand', 'internal_self', 'internal_competitor', 'franchise', 'independent', 'shared_location', 'uncertain'];

    public const RELEVANCES = ['direct', 'offering_specific', 'indirect', 'search_only', 'irrelevant', 'uncertain'];

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly ProspectBudgetService $budgets,
        private readonly ProspectProviderCheckpointService $checkpoints,
        private readonly LocalVisibilityService $visibility,
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @return array<string, mixed>
     */
    public function analyze(
        ?ProspectReport $report,
        array $business,
        array $comparison,
        array $searchVisibility,
        array $searchDemand,
        array $serviceInventory,
        string $language,
        string $locationName,
        ?string $reference,
        bool $internalValidation,
        float &$providerCost,
        bool $enrich = true,
        array $priorIntelligence = [],
    ): array {
        $discovered = $this->discover($business, $comparison, $searchVisibility);

        if ($enrich && $report instanceof ProspectReport) {
            $discovered = $this->enrich(
                $report,
                $business,
                $discovered,
                $language,
                $locationName,
                $reference,
                $internalValidation,
                $providerCost,
            );
        } elseif ($priorIntelligence !== []) {
            $discovered = $this->inheritProfiles($discovered, $priorIntelligence);
        }

        $discovered = $this->reclassify($discovered, $business);
        $probe = $this->probe(
            [...$business, 'service_inventory' => $serviceInventory],
            $comparison,
            $searchVisibility,
            $searchDemand,
        );
        $offeringRanking = $this->visibility->offeringRanking($probe);
        $candidates = $this->relevanceCandidates($discovered);
        $interpretation = $this->interpret($business, $searchVisibility, $candidates, $serviceInventory, $offeringRanking);
        $discovered = $this->applyRelevance($discovered, (array) ($interpretation['classifications'] ?? []));
        $discovered = $this->bucketize($this->flatRows($discovered));

        $gaps = $this->serviceGaps($probe, $business, $discovered, $searchVisibility, $searchDemand, $offeringRanking);
        $keywordComparisons = $this->keywordComparisons($searchVisibility, $searchDemand, $discovered);
        $profileComparisons = $this->profileComparisons($business, $discovered);
        $input = $this->input($business, $comparison, $searchVisibility, $searchDemand, $serviceInventory);
        $interpretation['summary'] = $this->deterministicSummary(
            $business,
            $discovered,
            $gaps,
            $keywordComparisons,
            $profileComparisons,
        );

        return [
            ...$interpretation,
            'direct' => $this->publicRows($discovered['direct']),
            'service_specific' => $this->publicRows($discovered['service_specific']),
            'search_result' => $this->publicRows($discovered['search_result']),
            'branches' => $this->publicRows($discovered['branches']),
            'internal' => $this->publicRows($discovered['internal']),
            'co_located' => $this->publicRows($discovered['co_located']),
            'competitors' => $this->authoritativeRows($discovered),
            'gaps' => $gaps,
            'keyword_comparisons' => $keywordComparisons,
            'profile_comparisons' => $profileComparisons,
            'gap_opportunities' => $this->gapOpportunities($gaps),
            'unmeasured_offerings' => $this->unmeasuredOfferings($offeringRanking),
            'measurement_basis' => $this->measurementBasis($searchVisibility),
            'input_fingerprint' => app(IntelligenceVersions::class)->fingerprint($input),
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $searchVisibility
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    public function discover(array $business, array $comparison, array $searchVisibility): array
    {
        $rows = [];

        foreach ((array) ($searchVisibility['geographic'] ?? []) as $scan) {
            foreach ((array) ($scan['competitors'] ?? []) as $competitor) {
                if ($this->sameBusiness($business, $competitor) || blank($competitor['name'] ?? null)) {
                    continue;
                }

                $key = CompetitorIdentity::key($competitor);
                $rows[$key] = $this->fillObservation($rows[$key] ?? $this->emptyRow($competitor), $competitor);
                $rows[$key]['top_three_cells'] += (int) ($competitor['top_three_cells'] ?? 0);
                $rows[$key]['top_ten_cells'] += (int) ($competitor['top_ten_cells'] ?? 0);
                $rows[$key]['keywords'][] = (string) ($scan['keyword'] ?? '');
            }
        }

        foreach ((array) ($comparison['competitors'] ?? []) as $competitor) {
            if (blank($competitor['name'] ?? null)) {
                continue;
            }

            $key = CompetitorIdentity::key($competitor);

            if (isset($rows[$key])) {
                $rows[$key] = $this->fillObservation($rows[$key], $competitor);
                $rows[$key]['distance_meters'] = $competitor['distance_meters'] ?? $rows[$key]['distance_meters'] ?? null;
                $rows[$key]['keywords'] = array_values(array_unique([...$rows[$key]['keywords'], ...(array) ($competitor['queries'] ?? [])]));

                continue;
            }

            $row = $this->emptyRow($competitor);
            $row['keywords'] = (array) ($competitor['queries'] ?? []);
            $row['distance_meters'] = $competitor['distance_meters'] ?? null;
            $rows[$key] = $row;
        }

        $rows = CompetitorIdentity::deduplicate($rows);
        $campusAnchor = $this->campusAnchor($business, $rows);

        $rows = collect($rows)
            ->map(function (array $row) use ($business, $campusAnchor): array {
                $row['keywords'] = array_values(array_unique((array) ($row['keywords'] ?? [])));
                $row['ownership'] = $this->ownershipOf($business, $row, $campusAnchor);
                $row['relevance'] = 'uncertain';
                $row['relationship'] = $this->bucketFor($row['ownership'], 'uncertain');

                return $row;
            })
            ->sortByDesc(fn (array $row): int => ($row['top_three_cells'] ?? 0) * 1000 + ($row['top_ten_cells'] ?? 0) * 10)
            ->values()
            ->all();

        return $this->bucketize($rows);
    }

    /**
     * @param  array<string, mixed>  $competitor
     * @return array<string, mixed>
     */
    private function emptyRow(array $competitor): array
    {
        return [
            'name' => (string) ($competitor['name'] ?? ''),
            'address' => (string) ($competitor['address'] ?? ''),
            'place_id' => $competitor['place_id'] ?? null,
            'cid' => $competitor['cid'] ?? null,
            'website' => (string) ($competitor['website'] ?? ''),
            'domain' => (string) ($competitor['domain'] ?? ''),
            'latitude' => is_numeric($competitor['latitude'] ?? null) ? (float) $competitor['latitude'] : null,
            'longitude' => is_numeric($competitor['longitude'] ?? null) ? (float) $competitor['longitude'] : null,
            'category' => (string) ($competitor['category'] ?? ''),
            'rating' => is_numeric($competitor['rating'] ?? null) ? (float) $competitor['rating'] : null,
            'review_count' => is_numeric($competitor['review_count'] ?? null) ? (int) $competitor['review_count'] : null,
            'top_three_cells' => 0,
            'top_ten_cells' => 0,
            'keywords' => [],
        ];
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $priorIntelligence
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    private function inheritProfiles(array $discovered, array $priorIntelligence): array
    {
        $profiles = [];

        foreach (self::RELATIONSHIPS as $bucket) {
            foreach ((array) ($priorIntelligence[$bucket] ?? []) as $row) {
                if (is_array($row['profile'] ?? null)) {
                    $profiles[CompetitorIdentity::key($row)] = $row['profile'];
                }
            }
        }

        foreach (self::RELATIONSHIPS as $bucket) {
            foreach (($discovered[$bucket] ?? []) as $index => $row) {
                $profile = $profiles[CompetitorIdentity::key($row)] ?? null;
                $discovered[$bucket][$index]['profile'] = $profile;
                $discovered[$bucket][$index]['profile_status'] = $profile === null ? null : 'observed';
                if (is_array($profile) && filled($profile['website'] ?? null)) {
                    $discovered[$bucket][$index]['website'] = (string) $profile['website'];
                    $discovered[$bucket][$index]['domain'] = CompetitorIdentity::websiteDomain((string) $profile['website']);
                }
            }
        }

        return $discovered;
    }

    /**
     * Stable input fingerprint for reuse decisions. This excludes provider
     * observations, which are reused separately from AI wording.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @return array<string, mixed>
     */
    public function input(
        array $business,
        array $comparison,
        array $searchVisibility,
        array $searchDemand,
        array $serviceInventory = [],
    ): array {
        $competitors = collect((array) ($comparison['competitors'] ?? []))
            ->map(fn (array $competitor): array => Arr::only($competitor, [
                'name', 'place_id', 'cid', 'category', 'rating', 'review_count',
            ]))
            ->values()
            ->all();

        $probeBusiness = $business;
        if ($serviceInventory !== []) {
            $probeBusiness['service_inventory'] = $serviceInventory;
        }

        return [
            'business' => Arr::only($business, ['business_name', 'category', 'address', 'place_id', 'cid', 'website']),
            'comparison_competitors' => $competitors,
            'scan_competitors' => collect((array) ($searchVisibility['geographic'] ?? []))
                ->map(fn (array $scan): array => [
                    'keyword' => (string) ($scan['keyword'] ?? ''),
                    'competitors' => collect((array) ($scan['competitors'] ?? []))
                        ->map(fn (array $competitor): array => Arr::only($competitor, [
                            'name', 'place_id', 'cid', 'address', 'category', 'website', 'domain',
                            'top_three_cells', 'top_ten_cells',
                        ]))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
            'service_inventory' => $this->visibility->offeringRanking($this->probe($probeBusiness, $comparison, $searchVisibility, $searchDemand)),
        ];
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array<int, array<string, mixed>>
     */
    private function flatRows(array $discovered): array
    {
        return collect(self::RELATIONSHIPS)
            ->flatMap(fn (string $bucket): array => array_map(
                fn (array $row): array => [...$row, 'bucket' => $bucket],
                (array) ($discovered[$bucket] ?? []),
            ))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    private function bucketize(array $rows): array
    {
        $sort = fn (array $list): array => collect($list)
            ->sortByDesc(fn (array $row): int => ($row['top_three_cells'] ?? 0) * 1000 + ($row['top_ten_cells'] ?? 0) * 10)
            ->values()
            ->all();

        return [
            'direct' => $sort(collect($rows)->where('relationship', 'direct')->all()),
            'service_specific' => $sort(collect($rows)->where('relationship', 'service_specific')->all()),
            'search_result' => $sort(collect($rows)->where('relationship', 'search_result')->all()),
            'branches' => $sort(collect($rows)->where('relationship', 'branch')->all()),
            'internal' => $sort(collect($rows)->where('relationship', 'internal')->all()),
            'co_located' => $sort(collect($rows)->where('relationship', 'co_located')->all()),
        ];
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $business
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    private function reclassify(array $discovered, array $business): array
    {
        $rows = $this->flatRows($discovered);

        $nameGroups = collect($rows)
            ->filter(fn (array $row): bool => filled($row['name'] ?? null))
            ->groupBy(fn (array $row): string => $this->normalize((string) $row['name']));
        $domainGroups = collect($rows)
            ->filter(fn (array $row): bool => filled($this->websiteDomain((string) ($row['website'] ?? '')) ?? $this->websiteDomain((string) ($row['domain'] ?? ''))))
            ->groupBy(fn (array $row): string => $this->websiteDomain((string) ($row['website'] ?? '')) ?? $this->websiteDomain((string) ($row['domain'] ?? '')));

        $rows = collect($rows)
            ->map(function (array $row) use ($nameGroups, $domainGroups): array {
                $name = $this->normalize((string) ($row['name'] ?? ''));
                $sameNameGroup = $name !== '' ? ($nameGroups->get($name) ?? collect()) : collect();

                if ($sameNameGroup->count() > 1) {
                    $row['competitor_branch_group'] = $name;
                }

                if (in_array($row['ownership'] ?? null, ['other_location', 'internal_self', 'shared_location'], true)) {
                    return $row;
                }

                $domain = $this->websiteDomain((string) ($row['website'] ?? '')) ?? $this->websiteDomain((string) ($row['domain'] ?? ''));

                if ($domain !== null && $domainGroups->has($domain)) {
                    $group = $domainGroups->get($domain);
                    $sameName = $group->filter(fn (array $other): bool => $this->normalize((string) ($other['name'] ?? '')) === $name);

                    if ($sameName->count() > 1) {
                        $row['competitor_branch_group'] = $domain;
                    } else {
                        $owner = $group
                            ->filter(fn (array $other): bool => $this->normalize((string) ($other['name'] ?? '')) !== $name)
                            ->filter(fn (array $other): bool => (int) ($other['top_three_cells'] ?? 0) > (int) ($row['top_three_cells'] ?? 0))
                            ->filter(fn (array $other): bool => $this->nearbyListing($row, $other, 350))
                            ->sortByDesc(fn (array $other): int => (int) ($other['top_three_cells'] ?? 0))
                            ->first();

                        if ($owner !== null && $this->normalize((string) ($owner['category'] ?? '')) === $this->normalize((string) ($row['category'] ?? ''))) {
                            $row['ownership'] = 'internal_competitor';
                            $row['belongs_to_name'] = (string) ($owner['name'] ?? '');
                        }
                    }
                }

                return $row;
            })
            ->map(fn (array $row): array => [
                ...$row,
                'relationship' => $this->bucketFor((string) ($row['ownership'] ?? 'independent'), (string) ($row['relevance'] ?? 'uncertain')),
            ])
            ->values()
            ->all();

        return $this->bucketize($rows);
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array<int, array<string, mixed>>
     */
    private function relevanceCandidates(array $discovered): array
    {
        $limit = max(0, (int) config('services.prospect_intelligence.competitor_relevance_limit', 20));

        return collect($this->flatRows($discovered))
            ->filter(fn (array $row): bool => in_array($row['ownership'] ?? null, ['independent', 'uncertain', 'franchise'], true))
            ->map(function (array $row): array {
                $row['listing_id'] = CompetitorIdentity::key($row);

                return Arr::only($row, [
                    'listing_id', 'name', 'category', 'address', 'website', 'domain', 'rating',
                    'review_count', 'top_three_cells', 'top_ten_cells', 'keywords', 'profile',
                    'profile_status', 'distance_meters', 'ownership', 'competitor_branch_group',
                ]);
            })
            ->sortByDesc(fn (array $row): int => (int) ($row['top_three_cells'] ?? 0) * 1000 + (int) ($row['top_ten_cells'] ?? 0) * 10)
            ->take(max(1, $limit))
            ->values()
            ->all();
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<int, array<string, mixed>>  $classifications
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    private function applyRelevance(array $discovered, array $classifications): array
    {
        $byId = collect($classifications)
            ->filter(fn (array $classification): bool => filled($classification['listing_id'] ?? null))
            ->keyBy(fn (array $classification): string => (string) $classification['listing_id'])
            ->all();

        $rows = collect($this->flatRows($discovered))
            ->map(function (array $row) use ($byId): array {
                $classification = $byId[CompetitorIdentity::key($row)] ?? null;

                if (in_array($row['ownership'] ?? null, ['other_location', 'internal_self', 'internal_competitor', 'shared_location'], true)) {
                    $row['relationship'] = $this->bucketFor((string) ($row['ownership'] ?? 'independent'), (string) ($row['relevance'] ?? 'uncertain'));

                    return $row;
                }

                $relevance = is_array($classification) && in_array($classification['relevance'] ?? null, self::RELEVANCES, true)
                    ? (string) $classification['relevance']
                    : 'uncertain';
                $row['relevance'] = $relevance;
                $row['relevance_confidence'] = is_array($classification) && is_numeric($classification['confidence'] ?? null)
                    ? max(0.0, min(1.0, (float) $classification['confidence']))
                    : null;
                $row['relevance_evidence'] = is_array($classification) ? (array) ($classification['evidence'] ?? []) : [];
                $row['relevance_reason'] = is_array($classification) ? (string) ($classification['reason'] ?? '') : '';
                $row['abstained'] = is_array($classification) ? (bool) ($classification['abstain'] ?? false) : false;
                $row['associated_organization'] = is_array($classification) ? ($classification['associated_organization'] ?? null) : null;
                $row['relationship'] = $this->bucketFor((string) ($row['ownership'] ?? 'independent'), $relevance);

                return $row;
            })
            ->values()
            ->all();

        return $this->bucketize($rows);
    }

    private function bucketFor(string $ownership, string $relevance): string
    {
        return match ($ownership) {
            'other_location', 'same_brand' => 'branch',
            'internal_self', 'internal_competitor' => 'internal',
            'shared_location' => 'co_located',
            default => match ($relevance) {
                'direct' => 'direct',
                'offering_specific', 'indirect' => 'service_specific',
                default => 'search_result',
            },
        };
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $row
     */
    private function ownershipOf(array $business, array $row, bool $campusAnchor = false): string
    {
        if ($this->sameBrand($business, $row)) {
            return 'other_location';
        }

        $businessDomain = $this->websiteDomain((string) ($business['website'] ?? ''));
        $rowDomain = CompetitorIdentity::websiteDomain((string) ($row['website'] ?? ''))
            ?? $this->websiteDomain((string) ($row['domain'] ?? ''));

        if ($businessDomain !== null && $rowDomain !== null && $businessDomain === $rowDomain) {
            return 'internal_self';
        }

        $businessName = $this->normalize((string) ($business['business_name'] ?? ''));
        $rowName = $this->normalize((string) ($row['name'] ?? ''));

        if ($businessName !== '' && $businessName !== $rowName && mb_strlen($businessName) >= 8 && str_contains($rowName, $businessName)) {
            return 'internal_self';
        }

        if ($this->coLocated($business, $row)) {
            return 'shared_location';
        }

        if ($campusAnchor && $this->sameCategoryOnCampus($business, $row)) {
            return 'internal_self';
        }

        return 'independent';
    }

    /**
     * A large venue such as a zoo, hospital, museum or hotel campus can have
     * several same-category public listings. When the venue already has
     * internal listings sharing its website, a same-category listing only a
     * short walk from the venue centre is treated as internal rather than as
     * a separate competitor.
     */
    private function sameCategoryOnCampus(array $business, array $row): bool
    {
        $businessCategory = $this->normalize((string) ($business['category'] ?? ''));
        $rowCategory = $this->normalize((string) ($row['category'] ?? ''));

        if ($businessCategory === '' || $businessCategory !== $rowCategory) {
            return false;
        }

        $businessLatitude = data_get($business, 'location.latitude', $business['latitude'] ?? null);
        $businessLongitude = data_get($business, 'location.longitude', $business['longitude'] ?? null);
        $rowLatitude = $row['latitude'] ?? null;
        $rowLongitude = $row['longitude'] ?? null;

        if (! is_numeric($businessLatitude) || ! is_numeric($businessLongitude) || ! is_numeric($rowLatitude) || ! is_numeric($rowLongitude)) {
            return false;
        }

        return $this->distanceMeters(
            (float) $businessLatitude,
            (float) $businessLongitude,
            (float) $rowLatitude,
            (float) $rowLongitude,
        ) <= (int) config('services.prospect_intelligence.competitor_internal_proximity_meters', 350);
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     */
    private function campusAnchor(array $business, array $rows): bool
    {
        $businessName = $this->normalize((string) ($business['business_name'] ?? ''));
        $businessDomain = $this->websiteDomain((string) ($business['website'] ?? ''));

        if ($businessDomain === null && $businessName === '') {
            return false;
        }

        foreach ($rows as $row) {
            $rowDomain = CompetitorIdentity::websiteDomain((string) ($row['website'] ?? ''))
                ?? $this->websiteDomain((string) ($row['domain'] ?? ''));

            if ($businessDomain !== null && $rowDomain !== null && $businessDomain === $rowDomain) {
                return true;
            }

            $rowName = $this->normalize((string) ($row['name'] ?? ''));

            if ($businessName !== '' && $businessName !== $rowName && mb_strlen($businessName) >= 8 && str_contains($rowName, $businessName)) {
                return true;
            }
        }

        return false;
    }

    private function distanceMeters(float $fromLatitude, float $fromLongitude, float $toLatitude, float $toLongitude): int
    {
        $fromLatitude = deg2rad($fromLatitude);
        $fromLongitude = deg2rad($fromLongitude);
        $toLatitude = deg2rad($toLatitude);
        $toLongitude = deg2rad($toLongitude);
        $half = sin(($toLatitude - $fromLatitude) / 2) ** 2
            + cos($fromLatitude) * cos($toLatitude) * sin(($toLongitude - $fromLongitude) / 2) ** 2;

        return (int) round(12742000 * asin(sqrt($half)));
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function nearbyListing(array $a, array $b, int $maxMeters): bool
    {
        foreach (['latitude', 'longitude'] as $field) {
            if (! is_numeric($a[$field] ?? null) || ! is_numeric($b[$field] ?? null)) {
                return false;
            }
        }

        return $this->distanceMeters(
            (float) $a['latitude'],
            (float) $a['longitude'],
            (float) $b['latitude'],
            (float) $b['longitude'],
        ) <= $maxMeters;
    }

    /**
     * Same address with no website evidence is a co-located business, not an
     * automatic competitor. The owner of each listing remains unknown.
     */
    private function coLocated(array $business, array $row): bool
    {
        $businessAddress = $this->normalize((string) ($business['address'] ?? ''));
        $rowAddress = $this->normalize((string) ($row['address'] ?? ''));

        return $businessAddress !== '' && $businessAddress === $rowAddress;
    }

    private function websiteDomain(string $website): ?string
    {
        return CompetitorIdentity::websiteDomain($website);
    }

    private function sameBrand(array $business, array $item): bool
    {
        $name = $this->normalize((string) ($business['business_name'] ?? ''));
        $candidate = $this->normalize((string) ($item['name'] ?? ''));

        if ($name === '' || $name !== $candidate) {
            return false;
        }

        $samePlace = filled($business['place_id'] ?? null) && filled($item['place_id'] ?? null)
            && hash_equals((string) $business['place_id'], (string) $item['place_id']);
        $sameCid = filled($business['cid'] ?? null) && filled($item['cid'] ?? null)
            && hash_equals((string) $business['cid'], (string) $item['cid']);

        return ! $samePlace && ! $sameCid;
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $item
     */
    private function sameBusiness(array $business, array $item): bool
    {
        if (filled($business['cid'] ?? null) && filled($item['cid'] ?? null)) {
            return hash_equals((string) $business['cid'], (string) $item['cid']);
        }
        if (filled($business['place_id'] ?? null) && filled($item['place_id'] ?? null)) {
            return hash_equals((string) $business['place_id'], (string) $item['place_id']);
        }

        return $this->normalize((string) ($business['business_name'] ?? '')) === $this->normalize((string) ($item['name'] ?? ''))
            && $this->normalize((string) ($business['address'] ?? '')) === $this->normalize((string) ($item['address'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array<string, mixed>
     */
    private function enrich(
        ProspectReport $report,
        array $business,
        array $discovered,
        string $language,
        string $locationName,
        ?string $reference,
        bool $internalValidation,
        float &$providerCost,
    ): array {
        $limit = max(0, (int) config('services.prospect_intelligence.competitor_enrichment_limit', 8));
        $candidates = collect($this->relevanceCandidates($discovered))
            ->filter(fn (array $competitor): bool => filled($competitor['place_id'] ?? null) || filled($competitor['cid'] ?? null))
            ->sortByDesc(fn (array $competitor): int => (int) ($competitor['top_three_cells'] ?? 0))
            ->values()
            ->all();

        foreach (array_slice($candidates, 0, $limit) as $competitor) {
            $key = CompetitorIdentity::key($competitor);

            try {
                $profile = $this->enrichOne(
                    $report,
                    $competitor,
                    $business,
                    $language,
                    $locationName,
                    $reference.':enrich:'.$key,
                    $internalValidation,
                    $providerCost,
                );
            } catch (Throwable) {
                $profile = null;
            }

            $discovered = $this->applyProfile($discovered, $competitor, $profile);
        }

        return $discovered;
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $competitor
     * @return array<string, mixed>
     */
    private function enrichOne(
        ProspectReport $report,
        array $competitor,
        array $business,
        string $language,
        string $locationName,
        string $reference,
        bool $internalValidation,
        float &$providerCost,
    ): array {
        $estimate = (float) config('services.prospect_intelligence.estimated_competitor_detail_cost_usd', 0.0054);
        $placeId = filled($competitor['place_id'] ?? null) ? (string) $competitor['place_id'] : null;
        $cid = filled($competitor['cid'] ?? null) ? (string) $competitor['cid'] : null;

        $callback = function () use ($placeId, $cid, $locationName, $language, $reference, $estimate, $internalValidation): array {
            $this->budgets->reserve($estimate, $reference, internalValidation: $internalValidation);

            try {
                $response = $this->client->businessInfoByIdentityLive($locationName, $placeId, $cid, $language);
                $this->budgets->settle($reference, $response['cost_usd'] ?? $estimate);

                return $response;
            } catch (Throwable $exception) {
                $this->budgets->settle($reference, null);

                throw $exception;
            }
        };
        $response = $this->checkpoints->runWithoutSearch($report, $reference, 'competitor_profile:'.hash('sha256', (string) ($placeId ?? $cid ?? '')), $callback);
        $providerCost += (float) ($response['cost_usd'] ?? $estimate);
        $items = $this->flatten($response['items']);
        $item = $items[0] ?? null;

        if (! is_array($item)) {
            return [];
        }

        return $this->normalizeProfile($item);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function normalizeProfile(array $item): array
    {
        $rating = is_array($item['rating'] ?? null) ? $item['rating'] : [];

        return [
            'category' => (string) ($item['category'] ?? ''),
            'additional_categories' => (array) ($item['additional_categories'] ?? []),
            'services' => collect((array) ($item['services'] ?? []))
                ->map(fn (mixed $service): string => is_array($service)
                    ? (string) ($service['title'] ?? $service['name'] ?? '')
                    : (string) $service)
                ->map(fn (string $service): string => trim($service))
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'description' => trim((string) ($item['description'] ?? '')),
            'description_present' => filled($item['description'] ?? null),
            'website' => (string) ($item['url'] ?? $item['website'] ?? ''),
            'website_present' => filled($item['url'] ?? $item['website'] ?? null),
            'phone' => (string) ($item['phone'] ?? ''),
            'phone_present' => filled($item['phone'] ?? null),
            'work_hours' => $item['work_time'] ?? $item['work_hours'] ?? null,
            'hours_present' => filled(data_get($item, 'work_time.work_hours.timetable', $item['work_hours'] ?? null)),
            'rating' => is_numeric($rating['value'] ?? $item['rating'] ?? null) ? (float) ($rating['value'] ?? $item['rating']) : null,
            'review_count' => is_numeric($rating['votes_count'] ?? $item['votes_count'] ?? null) ? (int) ($rating['votes_count'] ?? $item['votes_count']) : null,
            'total_photos' => is_numeric($item['total_photos'] ?? null) ? (int) $item['total_photos'] : null,
            'attributes' => (array) ($item['attributes'] ?? []),
            'address' => (string) ($item['address'] ?? ''),
            'place_id' => filled($item['place_id'] ?? null) ? (string) $item['place_id'] : null,
            'cid' => filled($item['cid'] ?? null) ? (string) $item['cid'] : null,
            'observed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $competitor
     * @param  array<string, mixed>|null  $profile
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    private function applyProfile(array $discovered, array $competitor, ?array $profile): array
    {
        $key = CompetitorIdentity::key($competitor);

        foreach (self::RELATIONSHIPS as $bucket) {
            foreach (($discovered[$bucket] ?? []) as $index => $row) {
                if (CompetitorIdentity::key($row) === $key) {
                    $discovered[$bucket][$index]['profile'] = $profile;
                    $discovered[$bucket][$index]['profile_status'] = $profile === null ? 'unavailable' : 'observed';
                    if (is_array($profile) && filled($profile['website'] ?? null)) {
                        $discovered[$bucket][$index]['website'] = (string) $profile['website'];
                        $discovered[$bucket][$index]['domain'] = CompetitorIdentity::websiteDomain((string) $profile['website']);
                    }
                }
            }
        }

        return $discovered;
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $serviceInventory
     * @param  array<string, mixed>  $offeringRanking
     * @return array<string, mixed>
     */
    private function interpret(
        array $business,
        array $searchVisibility,
        array $candidates,
        array $serviceInventory,
        array $offeringRanking,
    ): array {
        $feature = AiBrainFeature::query()->where('key', self::FEATURE)->first();
        $prompt = $feature?->prompts()
            ->where('key', self::PROMPT)
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->first();

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return $this->fallback($business, $candidates);
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'business_category' => (string) ($business['category'] ?? ''),
            'business_address' => (string) ($business['address'] ?? ''),
            'business_evidence' => json_encode($this->businessEvidence($business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'confirmed_offerings' => json_encode($this->offeringSummary($offeringRanking), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'candidates' => json_encode($this->sanitizeCandidates($candidates), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'measurement_basis' => json_encode($this->measurementBasis($searchVisibility), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            // Backward-compatible variables for earlier prompt versions. New
            // versions use the candidate-centric fields above. Relevance is
            // not yet established at this point, so all candidates are passed
            // as search-result appearances.
            'direct_competitors' => '[]',
            'service_specific_competitors' => '[]',
            'search_result_competitors' => json_encode($this->sanitizeCandidates($candidates), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'branches' => '[]',
            'internal_competitors' => '[]',
            'co_located_competitors' => '[]',
            'service_gaps' => '[]',
            'gap_opportunities' => '[]',
            'unmeasured_offerings' => '[]',
            'keyword_comparisons' => '[]',
            'profile_comparisons' => '[]',
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $maxOutputTokens = (int) config('services.prospect_intelligence.competitor_ai_max_output_tokens', 3600);

        try {
            $reservation = $this->aiBudgets->reserveOperation(
                $feature,
                self::PROMPT,
                $provider,
                is_string($model) ? $model : null,
                $maxOutputTokens,
                projectedInputTokens: 8000,
                operationCap: (float) config('services.prospect_intelligence.competitor_ai_cost_limit_usd', 0.08),
            );
            $attempts = 0;

            while (true) {
                try {
                    $result = $this->router->run(
                        $provider,
                        is_string($model) ? $model : null,
                        ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                        [
                            'schema' => ProspectIntelligenceSchemas::competitorInterpretation(),
                            'schema_name' => self::PROMPT,
                            'max_output_tokens' => $maxOutputTokens,
                            'thinking' => 'disabled',
                            'timeout' => 90,
                        ],
                    );

                    break;
                } catch (Throwable $exception) {
                    $attempts++;

                    if ($attempts >= 2 || ! in_array($exception->category ?? null, ['invalid_response', 'empty_response'], true)) {
                        throw $exception;
                    }
                }
            }
            $this->aiBudgets->settleSuccess($reservation, $result);

            return [
                'mode' => 'adaptive',
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'provider' => $result->provider,
                'model' => $result->model,
                'classifications' => $this->validateClassifications(
                    (array) ($result->structured['classifications'] ?? []),
                    $candidates,
                    collect((array) ($offeringRanking['offerings'] ?? []))->pluck('offering')->all(),
                ),
                'summary' => (string) ($result->structured['summary'] ?? ''),
                'strengths' => (array) ($result->structured['strengths'] ?? []),
                'investigations' => (array) ($result->structured['investigations'] ?? []),
            ];
        } catch (Throwable $exception) {
            if (isset($reservation)) {
                $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            return [
                ...$this->fallback($business, $candidates),
                'mode' => 'fallback',
                'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'reason_detail' => mb_substr($exception->getMessage(), 0, 400),
            ];
        }
    }

    /**
     * Non-measured context the AI may use for commercial understanding. Facts
     * stay code-owned; this only adds the audited business context that is
     * already part of the public listing.
     *
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function businessEvidence(array $business): array
    {
        return [
            'description' => trim((string) data_get($business, 'description', '')),
            'website' => trim((string) data_get($business, 'website', '')),
            'services' => collect((array) data_get($business, 'services', []))
                ->map(fn (mixed $service): string => is_array($service)
                    ? (string) ($service['name'] ?? $service['title'] ?? '')
                    : (string) $service)
                ->map(fn (string $service): string => trim($service))
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'business_model' => data_get($business, 'business_model'),
            'service_area' => data_get($business, 'service_area'),
            'rating' => is_numeric(data_get($business, 'rating')) ? (float) data_get($business, 'rating') : null,
            'review_count' => is_numeric(data_get($business, 'review_count')) ? (int) data_get($business, 'review_count') : null,
            'total_photos' => is_numeric(data_get($business, 'total_photos')) ? (int) data_get($business, 'total_photos') : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $classifications
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, mixed>  $confirmedOfferings
     * @return array<int, array<string, mixed>>
     */
    private function validateClassifications(array $classifications, array $candidates, array $confirmedOfferings = []): array
    {
        $allowed = array_fill_keys(self::RELEVANCES, true);
        $candidateIds = array_fill_keys(array_map(fn (array $row): string => (string) $row['listing_id'], $candidates), true);
        $offeringNames = collect($confirmedOfferings)
            ->map(fn (mixed $offering): string => $this->normalize((string) $offering))
            ->filter()
            ->values()
            ->all();

        return collect($classifications)
            ->filter(fn (array $classification): bool => isset($candidateIds[(string) ($classification['listing_id'] ?? '')]))
            ->map(function (array $classification) use ($allowed, $offeringNames): array {
                $normalized = $this->normalizeClassification($classification, $allowed);

                if ($normalized['relevance'] === 'offering_specific' && ! $this->referencesConfirmedOffering($normalized, $offeringNames)) {
                    $normalized['relevance'] = 'search_only';
                    $normalized['abstain'] = true;
                }

                return $normalized;
            })
            ->values()
            ->all();
    }

    /**
     * The AI must never pair a confirmed competitor label with an explanation
     * that says the overlap is unconfirmed, or with an abstention. When that
     * happens, the authoritative result is downgraded to an honest
     * search-result appearance rather than presented as a verified competitor.
     *
     * @param  array<string, mixed>  $classification
     * @param  array<string, true>  $allowed
     * @return array<string, mixed>
     */
    private function normalizeClassification(array $classification, array $allowed): array
    {
        $relevance = isset($allowed[$classification['relevance'] ?? null])
            ? (string) $classification['relevance']
            : 'uncertain';
        $abstain = (bool) ($classification['abstain'] ?? false);
        $reason = mb_strtolower(trim((string) ($classification['reason'] ?? '')));
        $contradictions = [
            'no confirmed', 'not confirmed', 'unconfirmed', 'cannot confirm', 'can not confirm',
            'not established', 'insufficient evidence', 'does not provide', 'does not offer',
            'no confirmed overlap', 'destination area', 'area grouping', 'geographic district',
            'shopping district', 'entertainment district', 'office tower', 'parking facility',
            'parking garage', 'not a single', 'landmark building', 'destination listing',
            'not a confirmed', 'lacks confirmed', 'not clearly a', 'not a full',
            'destination rather', 'rather than a single', 'museum-campus destination',
        ];

        if (in_array($relevance, ['direct', 'offering_specific', 'indirect'], true)
            && ($abstain
                || collect($contradictions)->contains(fn (string $phrase): bool => str_contains($reason, $phrase))
                || preg_match('/\bno\b[^.]{0,60}\bis (confirmed|established|evidenced)\b/iu', $reason) === 1
                || preg_match('/\bno\b[^.]{0,80}\b(offering|service|deli|cafeteria)\b[^.]{0,40}\b(confirmed|evidenced|established)\b/iu', $reason) === 1)) {
            $relevance = 'search_only';
            $abstain = true;
        }

        return [
            'listing_id' => (string) $classification['listing_id'],
            'name' => (string) ($classification['name'] ?? ''),
            'relevance' => $relevance,
            'confidence' => is_numeric($classification['confidence'] ?? null) ? max(0.0, min(1.0, (float) $classification['confidence'])) : null,
            'evidence' => (array) ($classification['evidence'] ?? []),
            'reason' => (string) ($classification['reason'] ?? ''),
            'abstain' => $abstain,
            'associated_organization' => $classification['associated_organization'] ?? null,
        ];
    }

    /**
     * An offering-specific competitor must reference one of the audited
     * business's verified offerings. Coffee-shop, SEO or other category words
     * that are not part of the verified offering inventory do not qualify.
     *
     * @param  array<string, mixed>  $classification
     * @param  array<int, string>  $offeringNames
     */
    private function referencesConfirmedOffering(array $classification, array $offeringNames): bool
    {
        if ($offeringNames === []) {
            return false;
        }

        $text = mb_strtolower((string) ($classification['reason'] ?? '').' '.implode(' ', (array) ($classification['evidence'] ?? [])));

        return collect($offeringNames)->contains(function (string $offering) use ($text): bool {
            if ($offering === '') {
                return false;
            }

            if (str_contains($text, $offering)) {
                return true;
            }

            $base = trim((string) preg_replace('/\b(service|services|repair|installation|install|and)\b/iu', ' ', $offering));
            $base = trim((string) preg_replace('/\s+/u', ' ', $base));

            return $base !== '' && str_contains($text, $base);
        });
    }

    /**
     * Re-apply the deterministic relevance rules to an already stored
     * intelligence payload. This keeps historical snapshots honest when the
     * rules are tightened, without another AI call.
     *
     * @param  array<string, mixed>  $intelligence
     * @param  array<int, mixed>  $confirmedOfferings
     * @return array<string, mixed>
     */
    public function reconcileIntelligence(array $intelligence, array $confirmedOfferings = [], ?string $businessName = null): array
    {
        $allowed = array_fill_keys(self::RELEVANCES, true);
        $offeringNames = collect($confirmedOfferings)
            ->map(fn (mixed $offering): string => $this->normalize((string) $offering))
            ->filter()
            ->values()
            ->all();

        $bucketPayload = Arr::only($intelligence, self::RELATIONSHIPS);

        if (collect($bucketPayload)->flatten(1)->isEmpty() && filled($intelligence['competitors'] ?? null)) {
            $bucketPayload = array_fill_keys(self::RELATIONSHIPS, []);

            foreach ((array) $intelligence['competitors'] as $row) {
                $relationship = in_array($row['relationship'] ?? null, self::RELATIONSHIPS, true)
                    ? (string) $row['relationship']
                    : 'search_result';
                $bucketPayload[$relationship][] = $row;
            }
        }

        $rows = $this->flatRows($bucketPayload);

        $rows = array_map(function (array $row) use ($allowed, $offeringNames): array {
            $classification = $this->normalizeClassification([
                'listing_id' => CompetitorIdentity::key($row),
                'name' => (string) ($row['name'] ?? ''),
                'relevance' => (string) ($row['relevance'] ?? 'uncertain'),
                'confidence' => $row['relevance_confidence'] ?? null,
                'evidence' => (array) ($row['relevance_evidence'] ?? []),
                'reason' => (string) ($row['relevance_reason'] ?? ''),
                'abstain' => (bool) ($row['abstained'] ?? false),
                'associated_organization' => $row['associated_organization'] ?? null,
            ], $allowed);

            if ($classification['relevance'] === 'offering_specific' && ! $this->referencesConfirmedOffering($classification, $offeringNames)) {
                $classification['relevance'] = 'search_only';
                $classification['abstain'] = true;
            }

            $row['relevance'] = $classification['relevance'];
            $row['relevance_confidence'] = $classification['confidence'];
            $row['relevance_reason'] = $classification['reason'];
            $row['relevance_evidence'] = $classification['evidence'];
            $row['abstained'] = $classification['abstain'];
            $row['associated_organization'] = $classification['associated_organization'];
            $row['relationship'] = $this->bucketFor((string) ($row['ownership'] ?? 'independent'), $classification['relevance']);

            return $row;
        }, $rows);

        $reconciled = $this->bucketize($rows);

        return [
            ...$intelligence,
            'summary' => $businessName === null
                ? ($intelligence['summary'] ?? '')
                : $this->deterministicSummary(
                    ['business_name' => $businessName],
                    $reconciled,
                    (array) ($intelligence['gaps'] ?? []),
                    (array) ($intelligence['keyword_comparisons'] ?? []),
                    (array) ($intelligence['profile_comparisons'] ?? []),
                ),
            'direct' => $this->publicRows($reconciled['direct']),
            'service_specific' => $this->publicRows($reconciled['service_specific']),
            'search_result' => $this->publicRows($reconciled['search_result']),
            'branches' => $this->publicRows($reconciled['branches']),
            'internal' => $this->publicRows($reconciled['internal']),
            'co_located' => $this->publicRows($reconciled['co_located']),
            'competitors' => $this->authoritativeRows($reconciled),
        ];
    }

    /**
     * @param  array<string, mixed>  $offeringRanking
     * @return array<int, array<string, mixed>>
     */
    private function offeringSummary(array $offeringRanking): array
    {
        return collect((array) ($offeringRanking['offerings'] ?? []))
            ->map(fn (array $offering): array => Arr::only($offering, ['offering_id', 'offering', 'measurement', 'measured_keywords', 'status']))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeCandidates(array $candidates): array
    {
        return array_map(function (array $candidate): array {
            $profile = is_array($candidate['profile'] ?? null)
                ? Arr::only($candidate['profile'], ['category', 'additional_categories', 'services', 'description', 'website', 'total_photos'])
                : null;

            return [
                'listing_id' => (string) $candidate['listing_id'],
                'name' => (string) ($candidate['name'] ?? ''),
                'category' => (string) ($candidate['category'] ?? ''),
                'address' => (string) ($candidate['address'] ?? ''),
                'website' => (string) ($candidate['website'] ?? ''),
                'domain' => (string) ($candidate['domain'] ?? ''),
                'rating' => $candidate['rating'] ?? null,
                'review_count' => $candidate['review_count'] ?? null,
                'top_three_cells' => (int) ($candidate['top_three_cells'] ?? 0),
                'top_ten_cells' => (int) ($candidate['top_ten_cells'] ?? 0),
                'keywords' => array_values(array_unique((array) ($candidate['keywords'] ?? []))),
                'profile' => $profile,
                'profile_status' => (string) ($candidate['profile_status'] ?? 'not_collected'),
                'ownership' => (string) ($candidate['ownership'] ?? 'independent'),
                'competitor_branch_group' => $candidate['competitor_branch_group'] ?? null,
            ];
        }, $candidates);
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    private function fallback(array $business, array $candidates): array
    {
        return [
            'summary' => 'The sampled Google Maps searches surfaced '.count($candidates).' other business listing'.(count($candidates) === 1 ? '' : 's').'. I have not yet established which of these are genuine commercial competitors for '.($business['business_name'] ?? 'this business').', so I am presenting them as search-result appearances rather than verified competitors.',
            'strengths' => [],
            'investigations' => [],
            'classifications' => array_map(fn (array $candidate): array => [
                'listing_id' => (string) $candidate['listing_id'],
                'name' => (string) ($candidate['name'] ?? ''),
                'relevance' => 'uncertain',
                'confidence' => null,
                'evidence' => [],
                'reason' => 'Commercial relevance has not been established.',
                'abstain' => true,
                'associated_organization' => null,
            ], $candidates),
            'mode' => 'deterministic',
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @param  array<string, mixed>  $offeringRanking
     * @return array<int, array<string, mixed>>
     */
    public function serviceGaps(
        ProspectReport $report,
        array $business,
        array $discovered,
        array $searchVisibility,
        array $searchDemand,
        array $offeringRanking = [],
    ): array {
        $offeringRanking = $offeringRanking !== [] ? $offeringRanking : $this->visibility->offeringRanking($report);
        $offerings = collect((array) ($offeringRanking['offerings'] ?? []))
            ->where('measurement', 'measured')
            ->filter(fn (array $offering): bool => in_array($offering['status'] ?? null, ['weak', 'potential'], true))
            ->values();

        if ($offerings->isEmpty()) {
            return [];
        }

        $scans = collect((array) ($searchVisibility['geographic'] ?? []))->keyBy('keyword');
        $relevant = collect([...$discovered['direct'], ...$discovered['service_specific']]);
        $gaps = [];

        foreach ($offerings as $offering) {
            foreach ((array) ($offering['measured_keywords'] ?? []) as $keyword) {
                $scan = $scans->get($keyword);

                if (! is_array($scan)) {
                    continue;
                }

                $valid = collect((array) ($scan['points'] ?? []))
                    ->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure')
                    ->count();

                if ($valid === 0) {
                    continue;
                }

                $targetTopThree = (int) ($offering['top_three'] ?? 0);
                $targetShare = is_numeric($offering['top_three_share'] ?? null) ? (float) $offering['top_three_share'] : 0.0;

                foreach ((array) ($scan['competitors'] ?? []) as $competitor) {
                    $name = (string) ($competitor['name'] ?? '');

                    if ($name === '' || $this->sameBusiness($business, $competitor)) {
                        continue;
                    }

                    $match = $relevant->first(fn (array $row): bool => CompetitorIdentity::key($row) === CompetitorIdentity::key($competitor));

                    if ($match === null) {
                        continue;
                    }

                    $competitorTopThree = (int) ($competitor['top_three_cells'] ?? 0);
                    $competitorShare = $valid > 0 ? round(100 * $competitorTopThree / $valid, 1) : 0.0;

                    if ($competitorTopThree <= $targetTopThree) {
                        continue;
                    }

                    $gaps[] = [
                        'offering' => (string) ($offering['offering'] ?? ''),
                        'offering_id' => (string) ($offering['offering_id'] ?? ''),
                        'keyword' => $keyword,
                        'competitor' => $name,
                        'competitor_relationship' => $match['relationship'] ?? 'service_specific',
                        'target_top_three_share' => $targetShare,
                        'competitor_top_three_share' => $competitorShare,
                        'reading' => $this->gapReading($keyword, $targetShare, $competitorShare, $name),
                        'evidence' => [
                            'verified_offering' => $offering['offering_id'],
                            'sampled_keyword' => $keyword,
                            'competitor_place_id' => $competitor['place_id'] ?? null,
                        ],
                    ];
                }
            }
        }

        return collect($gaps)
            ->sortByDesc(fn (array $gap): float => (float) $gap['competitor_top_three_share'] - (float) $gap['target_top_three_share'])
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array<int, array<string, mixed>>
     */
    public function keywordComparisons(array $searchVisibility, array $searchDemand, array $discovered): array
    {
        $rankings = collect($this->visibility->perKeywordRankings($searchVisibility))->keyBy('keyword');
        $ownBrand = collect((array) ($searchDemand['own_brand_keywords'] ?? []))
            ->map(fn (mixed $keyword): string => mb_strtolower(trim((string) (is_array($keyword) ? ($keyword['keyword'] ?? '') : $keyword))))
            ->filter()
            ->values();
        $competitorBrand = collect((array) ($searchDemand['competitor_brand_keywords'] ?? []))
            ->map(fn (mixed $keyword): string => mb_strtolower(trim((string) (is_array($keyword) ? ($keyword['keyword'] ?? '') : $keyword))))
            ->filter()
            ->values();
        $relevant = collect([...$discovered['direct'], ...$discovered['service_specific']]);

        return collect((array) ($searchVisibility['geographic'] ?? []))
            ->map(function (array $scan) use ($rankings, $relevant, $ownBrand, $competitorBrand): array {
                $keyword = (string) ($scan['keyword'] ?? '');
                $ranking = $rankings->get($keyword, []);
                $valid = max(0, (int) ($ranking['valid_points'] ?? 0));
                $points = collect((array) ($scan['points'] ?? []));
                $providerFailures = $points->where('status', 'provider_failure')->count();
                $notFound = (int) ($ranking['not_found'] ?? 0);
                $leading = collect((array) ($scan['competitors'] ?? []))
                    ->filter(fn (array $competitor): bool => filled($competitor['name'] ?? null)
                        && $relevant->contains(fn (array $row): bool => CompetitorIdentity::key($row) === CompetitorIdentity::key($competitor)))
                    ->sortByDesc(fn (array $competitor): int => (int) ($competitor['top_three_cells'] ?? 0))
                    ->take(3)
                    ->map(function (array $competitor) use ($valid, $relevant): array {
                        $match = $relevant->first(fn (array $row): bool => CompetitorIdentity::key($row) === CompetitorIdentity::key($competitor));

                        return [
                            'name' => (string) ($competitor['name'] ?? ''),
                            'relationship' => $match['relationship'] ?? 'search_result',
                            'relevance' => $match['relevance'] ?? null,
                            'top_three_cells' => (int) ($competitor['top_three_cells'] ?? 0),
                            'top_three_share' => $valid > 0 ? round(100 * (int) ($competitor['top_three_cells'] ?? 0) / $valid, 1) : null,
                        ];
                    })
                    ->values()
                    ->all();

                $lower = mb_strtolower($keyword);

                return [
                    'keyword' => $keyword,
                    'branded' => $ownBrand->contains($lower) || $competitorBrand->contains($lower),
                    'valid_points' => $valid,
                    'provider_failures' => $providerFailures,
                    'not_found' => $notFound,
                    'target' => [
                        'found_share' => $ranking['found_share'] ?? null,
                        'top_three_share' => $ranking['top_three_share'] ?? null,
                        'top_ten_share' => $ranking['top_ten_share'] ?? null,
                        'best_position' => $ranking['best_position'] ?? null,
                    ],
                    'leading_competitors' => $leading,
                    'coverage' => $valid > 0
                        ? 'The target and every listed competitor were measured on the same '.$valid.' valid sampled point'.($valid === 1 ? '' : 's').'.'
                        : 'No valid sampled points were available for this search.',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array<int, array<string, mixed>>
     */
    public function profileComparisons(array $business, array $discovered): array
    {
        $target = [
            'category' => (string) ($business['category'] ?? ''),
            'services' => $this->offeringNames((array) data_get($business, 'services', [])),
            'description' => trim((string) data_get($business, 'description', '')),
            'website' => trim((string) data_get($business, 'website', '')),
            'phone' => trim((string) data_get($business, 'phone', '')),
            'hours' => data_get($business, 'work_hours', data_get($business, 'working_hours', null)),
            'rating' => is_numeric($business['rating'] ?? null) ? (float) $business['rating'] : null,
            'review_count' => is_numeric($business['review_count'] ?? null) ? (int) $business['review_count'] : null,
            'total_photos' => is_numeric($business['total_photos'] ?? null) ? (int) $business['total_photos'] : null,
        ];

        return collect([...$discovered['direct'], ...$discovered['service_specific']])
            ->filter(fn (array $row): bool => ($row['profile_status'] ?? null) === 'observed' && is_array($row['profile'] ?? null))
            ->take(5)
            ->map(function (array $row) use ($target): array {
                $profile = (array) $row['profile'];
                $differences = [];

                foreach ([
                    'description' => ['present' => filled($target['description']), 'competitor_present' => filled($profile['description'] ?? null)],
                    'website' => ['present' => filled($target['website']), 'competitor_present' => filled($profile['website'] ?? null)],
                    'phone' => ['present' => filled($target['phone']), 'competitor_present' => filled($profile['phone'] ?? null)],
                    'hours' => ['present' => filled($target['hours']), 'competitor_present' => filled($profile['work_hours'] ?? null)],
                ] as $field => $check) {
                    if (! $check['competitor_present'] || $check['present']) {
                        continue;
                    }

                    $differences[] = [
                        'field' => $field,
                        'target' => null,
                        'competitor' => 'present',
                        'reading' => ucfirst($field).' is visible on this competitor\'s public profile but not on yours.',
                        'applicable' => in_array($field, ['description', 'website', 'phone', 'hours'], true),
                        'evidence' => 'public Google Business Info for the competitor and the audited profile',
                    ];
                }

                $competitorServices = $this->offeringNames((array) ($profile['services'] ?? []));

                if ($competitorServices !== []) {
                    $serviceOverlap = $this->offeringOverlap($target['services'], $competitorServices);
                    $reading = $serviceOverlap > 0
                        ? 'The competitor lists '.$serviceOverlap.' service'.($serviceOverlap === 1 ? '' : 's').' that match your verified offerings.'
                        : 'The competitor lists services that do not match your verified offerings.';

                    if ($target['services'] === []) {
                        $reading = 'The competitor lists '.count($competitorServices).' public service'.(count($competitorServices) === 1 ? '' : 's').' while no verified services are recorded for your profile.';
                    }

                    $differences[] = [
                        'field' => 'services',
                        'target' => $target['services'],
                        'competitor' => $competitorServices,
                        'reading' => $reading,
                        'applicable' => $serviceOverlap > 0,
                        'evidence' => 'public service lists on Google Business Info',
                    ];
                }

                if (is_numeric($profile['review_count'] ?? null) && is_numeric($target['review_count'])) {
                    $delta = (int) $profile['review_count'] - (int) $target['review_count'];
                    $differences[] = [
                        'field' => 'review_count',
                        'target' => (int) $target['review_count'],
                        'competitor' => (int) $profile['review_count'],
                        'reading' => $delta > 0
                            ? 'The competitor shows '.number_format($delta).' more public reviews than your profile.'
                            : 'Your profile shows '.number_format(abs($delta)).' more public reviews than this competitor.',
                        'applicable' => true,
                        'evidence' => 'latest public Google review counts',
                    ];
                }

                return [
                    'name' => (string) ($row['name'] ?? ''),
                    'relationship' => (string) ($row['relationship'] ?? ''),
                    'relevance' => (string) ($row['relevance'] ?? 'uncertain'),
                    'relevance_confidence' => $row['relevance_confidence'] ?? null,
                    'relevance_reason' => (string) ($row['relevance_reason'] ?? ''),
                    'profile' => $profile,
                    'differences' => $differences,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $gaps
     * @return array<int, array<string, mixed>>
     */
    private function gapOpportunities(array $gaps): array
    {
        return collect($gaps)
            ->groupBy(fn (array $gap): string => (string) ($gap['offering_id'] ?? $this->normalize((string) ($gap['offering'] ?? ''))))
            ->map(function (Collection $group, string $offeringId): array {
                $sorted = $group->sortByDesc(fn (array $gap): float => (float) $gap['competitor_top_three_share'] - (float) $gap['target_top_three_share'])->values();
                $strongest = $sorted->first();

                return [
                    'offering' => (string) ($sorted->first()['offering'] ?? $offeringId),
                    'offering_id' => $offeringId,
                    'gaps' => $sorted->all(),
                    'strongest_competitor' => (string) ($strongest['competitor'] ?? ''),
                    'strongest_keyword' => (string) ($strongest['keyword'] ?? ''),
                    'target_top_three_share' => $strongest['target_top_three_share'] ?? null,
                    'competitor_top_three_share' => $strongest['competitor_top_three_share'] ?? null,
                    'measurement_status' => 'measured',
                    'action' => $strongest === null
                        ? null
                        : 'Prioritise "'.$strongest['keyword'].'" for this confirmed offering. '.$strongest['competitor'].' was in the top three in '.$strongest['competitor_top_three_share'].'% of sampled points versus '.$strongest['target_top_three_share'].'% for this business.',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $offeringRanking
     * @return array<int, array<string, mixed>>
     */
    private function unmeasuredOfferings(array $offeringRanking): array
    {
        return collect((array) ($offeringRanking['offerings'] ?? []))
            ->filter(fn (array $offering): bool => ($offering['measurement'] ?? null) !== 'measured')
            ->map(fn (array $offering): array => [
                'offering' => (string) ($offering['offering'] ?? ''),
                'offering_id' => (string) ($offering['offering_id'] ?? ''),
                'measurement' => (string) ($offering['measurement'] ?? 'not_measured'),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $searchVisibility
     * @return array<string, mixed>
     */
    public function measurementBasis(array $searchVisibility): array
    {
        $scans = (array) ($searchVisibility['geographic'] ?? []);
        $points = collect($scans)->flatMap(fn (array $scan): array => (array) ($scan['points'] ?? []));

        return [
            'scans' => count($scans),
            'keywords' => array_values(array_unique(array_map(fn (array $scan): string => (string) ($scan['keyword'] ?? ''), $scans))),
            'valid_cells' => $points->where('status', '!=', 'provider_failure')->count(),
            'failed_cells' => $points->where('status', 'provider_failure')->count(),
            'surface' => 'Google Maps sampled coordinate observations',
        ];
    }

    /**
     * Current-scope measurement basis for a specific set of authoritative scans.
     *
     * @param  array<int, array<string, mixed>>  $scans
     * @return array<string, mixed>
     */
    public function measurementBasisForScans(array $scans): array
    {
        return $this->measurementBasis(['geographic' => array_values($scans)]);
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<int, array<string, mixed>>  $gaps
     * @param  array<int, array<string, mixed>>  $keywordComparisons
     * @param  array<int, array<string, mixed>>  $profileComparisons
     */
    public function deterministicSummary(
        array $business,
        array $discovered,
        array $gaps,
        array $keywordComparisons,
        array $profileComparisons,
    ): string {
        $businessName = (string) ($business['business_name'] ?? 'this business');
        $directCount = count($discovered['direct']);
        $serviceRows = (array) ($discovered['service_specific'] ?? []);
        $offeringSpecificCount = count(array_filter($serviceRows, fn (array $row): bool => ($row['relevance'] ?? null) === 'offering_specific'));
        $indirectCount = count(array_filter($serviceRows, fn (array $row): bool => ($row['relevance'] ?? null) === 'indirect'));
        $searchOnlyCount = count($discovered['search_result']);
        $internalCount = count($discovered['internal'] ?? []);
        $branchCount = count($discovered['branches'] ?? []);
        $validPoints = collect($keywordComparisons)->sum(fn (array $row): int => (int) ($row['valid_points'] ?? 0));
        $sentences = [];

        if ($directCount > 0 || $offeringSpecificCount > 0 || $indirectCount > 0) {
            $parts = [];

            if ($directCount > 0) {
                $parts[] = $directCount.' direct competitor'.($directCount === 1 ? '' : 's');
            }

            if ($offeringSpecificCount > 0) {
                $parts[] = $offeringSpecificCount.' offering-specific competitor'.($offeringSpecificCount === 1 ? '' : 's');
            }

            if ($indirectCount > 0) {
                $parts[] = $indirectCount.' broader alternative'.($indirectCount === 1 ? '' : 's');
            }

            $sentences[] = 'In the sampled Google Maps searches I identified '.implode(' and ', $parts).' for '.$businessName.'.';
        } else {
            $sentences[] = 'The sampled Google Maps searches did not surface a competitor that I could confidently confirm as commercially relevant to '.$businessName.'.';
        }

        if ($searchOnlyCount > 0) {
            $sentences[] = $searchOnlyCount.' other listing'.($searchOnlyCount === 1 ? '' : 's').' appeared in the searches but '.($searchOnlyCount === 1 ? 'has' : 'have').' not been confirmed as competitors.';
        }

        if ($internalCount > 0) {
            $sentences[] = $internalCount.' listing'.($internalCount === 1 ? '' : 's').' belonging to '.$businessName.' or to a listed competitor '.($internalCount === 1 ? 'was' : 'were').' kept out of the competitor counts.';
        }

        if ($branchCount > 0) {
            $sentences[] = $branchCount.' other location'.($branchCount === 1 ? '' : 's').' of this business '.($branchCount === 1 ? 'was' : 'were').' also kept separate.';
        }

        if ($gaps !== []) {
            $strongest = collect($gaps)->sortByDesc(fn (array $gap): float => (float) $gap['competitor_top_three_share'] - (float) $gap['target_top_three_share'])->first();
            $sentences[] = 'The largest measured top-three gap was for "'.$strongest['offering'].'" on "'.$strongest['keyword'].'": '.$strongest['competitor'].' appeared in the top three in '.$strongest['competitor_top_three_share'].'% of sampled points versus '.$strongest['target_top_three_share'].'% for '.$businessName.'.';
        }

        if ($validPoints > 0) {
            $sentences[] = 'These figures come from '.count($keywordComparisons).' sampled search'.(count($keywordComparisons) === 1 ? '' : 'es').' and '.$validPoints.' valid coordinate observations in total. They are Google Maps samples, not Local Pack positions, and they do not prove that any one profile field causes a ranking difference.';
        }

        return implode(' ', $sentences);
    }

    private function gapReading(string $keyword, float $targetShare, float $competitorShare, string $competitor): string
    {
        $difference = round($competitorShare - $targetShare, 1);

        return $competitor.' appeared in the top three for "'.$keyword.'" in '.$competitorShare.'% of sampled points compared with '.$targetShare.'% for this business ('.$difference.' percentage points more).';
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flatten(array $items, int $depth = 0): array
    {
        $flattened = [];

        foreach ($items as $item) {
            if (! is_array($item) || ($item['type'] ?? null) === 'maps_paid_item') {
                continue;
            }

            if (filled($item['title'] ?? null)) {
                $flattened[] = $item;

                continue;
            }

            if ($depth < 3) {
                $nested = is_array($item['items'] ?? null) ? (array) $item['items'] : (array_is_list($item) ? $item : []);
                $flattened = [...$flattened, ...$this->flatten($nested, $depth + 1)];
            }
        }

        return $flattened;
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', Str::ascii($value)) ?? ''));
    }

    private function offeringNames(array $offerings): array
    {
        return collect($offerings)
            ->map(fn (mixed $offering): string => is_array($offering)
                ? (string) ($offering['name'] ?? $offering['title'] ?? '')
                : (string) $offering)
            ->map(fn (string $offering): string => $this->normalize($offering))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function offeringOverlap(array $target, array $candidate): int
    {
        if ($target === [] || $candidate === []) {
            return 0;
        }

        return count(array_intersect($target, $candidate));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function publicRows(array $rows): array
    {
        return array_map(fn (array $row): array => Arr::except($row, ['keywords', 'cid']), $rows);
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array<int, array<string, mixed>>
     */
    private function authoritativeRows(array $discovered): array
    {
        $priority = [
            'direct' => 1,
            'service_specific' => 2,
            'search_result' => 3,
            'co_located' => 4,
            'branch' => 5,
            'internal' => 6,
        ];

        return collect($discovered)
            ->flatMap(fn (array $rows, string $relationship): array => array_map(
                fn (array $row): array => [...$this->publicRows([$row])[0], 'relationship' => $relationship],
                $rows,
            ))
            ->sortBy(fn (array $row): int => $priority[$row['relationship'] ?? 'search_result'] ?? 99)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     */
    private function probe(array $business, array $comparison, array $searchVisibility, array $searchDemand): ProspectReport
    {
        return new ProspectReport([
            'business_name' => $business['business_name'] ?? '',
            'category' => $business['category'] ?? null,
            'business_snapshot' => $business,
            'competitor_comparison' => $comparison,
            'search_visibility' => $searchVisibility,
            'search_demand' => $searchDemand,
            'service_inventory' => $business['service_inventory'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $competitor
     * @return array<string, mixed>
     */
    private function fillObservation(array $base, array $competitor): array
    {
        foreach ([
            'name' => 'name',
            'address' => 'address',
            'place_id' => 'place_id',
            'cid' => 'cid',
            'website' => 'website',
            'domain' => 'domain',
            'category' => 'category',
            'rating' => 'rating',
            'review_count' => 'review_count',
            'distance_meters' => 'distance_meters',
        ] as $from => $to) {
            if (blank($base[$to] ?? null) && filled($competitor[$from] ?? null)) {
                $base[$to] = $competitor[$from];
            }
        }

        foreach (['latitude', 'longitude'] as $field) {
            if (! is_numeric($base[$field] ?? null) && is_numeric($competitor[$field] ?? null)) {
                $base[$field] = (float) $competitor[$field];
            }
        }

        return $base;
    }
}
