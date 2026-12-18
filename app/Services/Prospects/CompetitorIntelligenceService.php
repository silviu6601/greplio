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
 * Deterministic code owns which businesses were observed, how often they
 * appeared and in which sampled searches. The AI interprets that evidence and
 * recommends investigations, but never changes the measurements or claims a
 * competitor causes a ranking difference.
 */
class CompetitorIntelligenceService
{
    public const FEATURE = 'competitor_intelligence';

    public const PROMPT = 'competitor_interpretation';

    public const RULES_VERSION = 'competitor-v2';

    public const RELATIONSHIPS = ['direct', 'service_specific', 'search_result', 'branch', 'internal', 'co_located'];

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

        if ($enrich) {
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

        $discovered = $this->reclassify($discovered, $business, $serviceInventory);
        $probe = $this->probe(
            [...$business, 'service_inventory' => $serviceInventory],
            $comparison,
            $searchVisibility,
            $searchDemand,
        );
        $gaps = $this->serviceGaps($probe, $business, $discovered, $searchVisibility, $searchDemand);
        $keywordComparisons = $this->keywordComparisons($searchVisibility, $searchDemand, $discovered);
        $profileComparisons = $this->profileComparisons($business, $discovered);
        $input = $this->input($business, $comparison, $searchVisibility, $searchDemand, $serviceInventory);
        $interpretation = $this->interpret(
            $business,
            $searchVisibility,
            $discovered,
            $gaps,
            $keywordComparisons,
            $profileComparisons,
            $serviceInventory,
        );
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
            'unmeasured_offerings' => $this->unmeasuredOfferings($business, $searchVisibility, $serviceInventory),
            'measurement_basis' => $this->measurementBasis($searchVisibility),
            'input_fingerprint' => app(IntelligenceVersions::class)->fingerprint($input),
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
                'name', 'place_id', 'cid', 'category', 'rating', 'review_count', 'sampled_best_position',
            ]))
            ->values()
            ->all();

        $probeBusiness = $business;
        if ($serviceInventory !== []) {
            $probeBusiness['service_inventory'] = $serviceInventory;
        }

        return [
            'business' => Arr::only($business, ['business_name', 'category', 'address', 'place_id', 'cid']),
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
                $competitor['relationship'] = $this->sameBrand($business, $competitor) ? 'branch' : null;
                $rows[$key] = $this->fillObservation($rows[$key] ?? [
                    'name' => (string) $competitor['name'],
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
                ], $competitor);
                if ($this->sameBrand($business, $competitor)) {
                    $rows[$key]['relationship'] = 'branch';
                }
                $rows[$key]['top_three_cells'] += (int) ($competitor['top_three_cells'] ?? 0);
                $rows[$key]['top_ten_cells'] += (int) ($competitor['top_ten_cells'] ?? 0);
                $rows[$key]['keywords'][] = (string) ($scan['keyword'] ?? '');
            }
        }

        foreach ((array) ($comparison['competitors'] ?? []) as $competitor) {
            $key = CompetitorIdentity::key($competitor);

            if (isset($rows[$key]) || blank($competitor['name'] ?? null)) {
                continue;
            }

            $rows[$key] = $this->fillObservation($rows[$key] ?? [
                'name' => (string) $competitor['name'],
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
                'keywords' => (array) ($competitor['queries'] ?? []),
                'distance_meters' => $competitor['distance_meters'] ?? null,
            ], $competitor);
            if ($this->sameBrand($business, $competitor)) {
                $rows[$key]['relationship'] = 'branch';
            }
        }

        $rows = CompetitorIdentity::deduplicate($rows);
        $targetCategory = $this->normalize((string) ($business['category'] ?? ''));
        $targetServices = $this->offeringNames((array) data_get($business, 'service_inventory.confirmed_offerings', []));
        $campusAnchor = $this->campusAnchor($business, $rows);

        return collect($rows)
            ->map(function (array $row) use ($targetCategory, $targetServices, $business, $campusAnchor): array {
                $row['keywords'] = array_values(array_unique((array) $row['keywords']));
                $row['relationship'] = $this->relationship(
                    $targetCategory,
                    $this->normalize((string) $row['category']),
                    $targetServices,
                    $this->offeringNames((array) data_get($row, 'profile.services', [])),
                    $row,
                    $business,
                    $campusAnchor,
                );

                return $row;
            })
            ->sortByDesc(fn (array $row): int => $row['top_three_cells'] * 1000 + $row['top_ten_cells'] * 10)
            ->pipe(fn (Collection $rows): array => [
                'direct' => $rows->where('relationship', 'direct')->values()->all(),
                'service_specific' => $rows->where('relationship', 'service_specific')->values()->all(),
                'search_result' => $rows->where('relationship', 'search_result')->values()->all(),
                'branches' => $rows->where('relationship', 'branch')->values()->all(),
                'internal' => $rows->where('relationship', 'internal')->values()->all(),
                'co_located' => $rows->where('relationship', 'co_located')->values()->all(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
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
        $candidates = collect([...$discovered['direct'], ...$discovered['service_specific']])
            ->filter(fn (array $competitor): bool => filled($competitor['place_id'] ?? null) || filled($competitor['cid'] ?? null))
            ->values()
            ->all();

        foreach (array_slice($candidates, 0, $limit) as $index => $competitor) {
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
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @return array<int, array<string, mixed>>
     */
    public function serviceGaps(
        ProspectReport $report,
        array $business,
        array $discovered,
        array $searchVisibility,
        array $searchDemand,
    ): array {
        $offeringRanking = $this->visibility->offeringRanking($report);
        $offerings = collect((array) ($offeringRanking['offerings'] ?? []))
            ->where('measurement', 'measured')
            ->filter(fn (array $offering): bool => in_array($offering['status'] ?? null, ['weak', 'potential'], true))
            ->values();

        if ($offerings->isEmpty()) {
            return [];
        }

        $scans = collect((array) ($searchVisibility['geographic'] ?? []))->keyBy('keyword');
        $allCompetitors = collect([...$discovered['direct'], ...$discovered['service_specific']]);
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

                    $match = $allCompetitors->first(fn (array $row): bool => CompetitorIdentity::key($row) === CompetitorIdentity::key($competitor));

                    if ($match === null || in_array($match['relationship'] ?? null, ['direct', 'service_specific'], true) === false) {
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
                        'competitor_relationship' => $match['relationship'],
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
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $serviceInventory
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}
     */
    private function reclassify(array $discovered, array $business, array $serviceInventory): array
    {
        $targetCategory = $this->normalize((string) ($business['category'] ?? ''));
        $targetServices = $this->offeringNames((array) ($serviceInventory['confirmed_offerings'] ?? []));
        $targetServices = $targetServices !== [] ? $targetServices : $this->offeringNames((array) data_get($business, 'services', []));
        $campusAnchor = $this->campusAnchor($business, collect([
            ...$discovered['direct'], ...$discovered['service_specific'], ...$discovered['search_result'],
            ...$discovered['branches'], ...$discovered['internal'], ...$discovered['co_located'],
        ])->all());

        $rows = collect([...$discovered['direct'], ...$discovered['service_specific'], ...$discovered['search_result'], ...$discovered['branches'], ...$discovered['internal'], ...$discovered['co_located']]);
        $nameGroups = $rows
            ->filter(fn (array $row): bool => filled($row['name'] ?? null))
            ->groupBy(fn (array $row): string => $this->normalize((string) $row['name']));
        $domainGroups = $rows
            ->filter(fn (array $row): bool => filled($this->websiteDomain((string) ($row['website'] ?? '')) ?? $this->websiteDomain((string) ($row['domain'] ?? ''))))
            ->groupBy(fn (array $row): string => $this->websiteDomain((string) ($row['website'] ?? '')) ?? $this->websiteDomain((string) ($row['domain'] ?? '')));

        $rows = $rows
            ->map(function (array $row) use ($nameGroups, $domainGroups): array {
                $name = $this->normalize((string) ($row['name'] ?? ''));
                $sameNameGroup = $name !== '' ? ($nameGroups->get($name) ?? collect()) : collect();

                if ($sameNameGroup->pluck('place_id')->filter()->unique()->count() > 1
                    || $sameNameGroup->pluck('cid')->filter()->unique()->count() > 1
                    || $sameNameGroup->pluck('address')->map(fn ($address): string => $this->normalize((string) $address))->filter()->unique()->count() > 1) {
                    $row['competitor_branch_group'] = $name;
                }

                if (in_array($row['relationship'] ?? null, ['branch', 'internal'], true)) {
                    return $row;
                }

                $domain = $this->websiteDomain((string) ($row['website'] ?? '')) ?? $this->websiteDomain((string) ($row['domain'] ?? ''));

                if ($domain !== null && $domainGroups->has($domain)) {
                    $group = $domainGroups->get($domain);
                    $sameName = $group->filter(fn (array $other): bool => $this->normalize((string) ($other['name'] ?? '')) === $this->normalize((string) ($row['name'] ?? '')));

                    if ($sameName->count() > 1) {
                        $row['competitor_branch_group'] = $domain;
                    } else {
                        $owner = $group
                            ->filter(fn (array $other): bool => $this->normalize((string) ($other['name'] ?? '')) !== $this->normalize((string) ($row['name'] ?? '')))
                            ->filter(fn (array $other): bool => (int) ($other['top_three_cells'] ?? 0) > (int) ($row['top_three_cells'] ?? 0))
                            ->filter(fn (array $other): bool => $this->nearbyListing($row, $other, 350))
                            ->sortByDesc(fn (array $other): int => (int) ($other['top_three_cells'] ?? 0))
                            ->first();

                        if ($owner !== null && $this->normalize((string) ($owner['category'] ?? '')) === $this->normalize((string) ($row['category'] ?? ''))) {
                            $row['relationship'] = 'internal';
                            $row['belongs_to_name'] = (string) ($owner['name'] ?? '');
                        }
                    }
                }

                return $row;
            })
            ->map(function (array $row) use ($targetCategory, $targetServices, $business, $campusAnchor): array {
                if (in_array($row['relationship'] ?? null, ['branch', 'internal'], true)) {
                    return $row;
                }

                $row['relationship'] = $this->relationship(
                    $targetCategory,
                    $this->normalize((string) $row['category']),
                    $targetServices,
                    $this->offeringNames((array) data_get($row, 'profile.services', [])),
                    $row,
                    $business,
                    $campusAnchor,
                );

                return $row;
            })
            ->sortByDesc(fn (array $row): int => ($row['top_three_cells'] ?? 0) * 1000 + ($row['top_ten_cells'] ?? 0) * 10)
            ->values();

        return [
            'direct' => $rows->where('relationship', 'direct')->values()->all(),
            'service_specific' => $rows->where('relationship', 'service_specific')->values()->all(),
            'search_result' => $rows->where('relationship', 'search_result')->values()->all(),
            'branches' => $rows->where('relationship', 'branch')->values()->all(),
            'internal' => $rows->where('relationship', 'internal')->values()->all(),
            'co_located' => $rows->where('relationship', 'co_located')->values()->all(),
        ];
    }

    /**
     * Per-keyword competitive comparison on the exact sampled grid used for
     * the target and every competitor. Nothing here changes a measured value.
     *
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
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<int, array<string, mixed>>  $gaps
     * @param  array<int, array<string, mixed>>  $keywordComparisons
     * @param  array<int, array<string, mixed>>  $profileComparisons
     * @return array<string, mixed>
     */
    private function interpret(
        array $business,
        array $searchVisibility,
        array $discovered,
        array $gaps,
        array $keywordComparisons,
        array $profileComparisons,
        array $serviceInventory,
    ): array {
        $feature = AiBrainFeature::query()->where('key', self::FEATURE)->first();
        $prompt = $feature?->prompts()
            ->where('key', self::PROMPT)
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->first();

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return $this->fallback($business, $discovered, $gaps, $searchVisibility);
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'business_category' => (string) ($business['category'] ?? ''),
            'direct_competitors' => json_encode($this->publicRows($discovered['direct']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'service_specific_competitors' => json_encode($this->publicRows($discovered['service_specific']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'search_result_competitors' => json_encode($this->publicRows($discovered['search_result']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'branches' => json_encode($this->publicRows($discovered['branches']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'internal_competitors' => json_encode($this->publicRows($discovered['internal']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'co_located_competitors' => json_encode($this->publicRows($discovered['co_located']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'service_gaps' => json_encode($gaps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'gap_opportunities' => json_encode($this->gapOpportunities($gaps), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'unmeasured_offerings' => json_encode($this->unmeasuredOfferings($business, $searchVisibility, $serviceInventory), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'keyword_comparisons' => json_encode($keywordComparisons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'profile_comparisons' => json_encode($profileComparisons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'measurement_basis' => json_encode($this->measurementBasis($searchVisibility), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $maxOutputTokens = (int) config('services.ai_brain.generation_max_output_tokens', 1800);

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
            $this->aiBudgets->settleSuccess($reservation, $result);

            return [
                'mode' => 'adaptive',
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'provider' => $result->provider,
                'model' => $result->model,
                ...(array) ($result->structured ?? []),
            ];
        } catch (Throwable $exception) {
            if (isset($reservation)) {
                $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            return [
                ...$this->fallback($business, $discovered, $gaps, $searchVisibility),
                'mode' => 'fallback',
                'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<int, array<string, mixed>>  $gaps
     * @param  array<string, mixed>  $searchVisibility
     * @return array<string, mixed>
     */
    private function fallback(array $business, array $discovered, array $gaps, array $searchVisibility): array
    {
        $directCount = count($discovered['direct']);
        $serviceCount = count($discovered['service_specific']);
        $summary = $directCount > 0
            ? 'I found '.$directCount.' same-category business'.($directCount === 1 ? '' : 'es').' in the sampled Maps searches for '.($business['business_name'] ?? 'this business').'.'
            : 'I did not find a same-category business in the sampled Maps searches.';

        if ($serviceCount > 0) {
            $summary .= ' I also separated '.$serviceCount.' related-category business'.($serviceCount === 1 ? '' : 'es').' that may compete for specific services without sharing the same primary category.';
        }

        if (count($discovered['internal'] ?? []) > 0) {
            $summary .= ' I recognised '.count($discovered['internal']).' listing'.(count($discovered['internal']) === 1 ? '' : 's').' belonging to this business rather than treating them as competitors.';
        }

        if ($gaps === []) {
            $summary .= ' The measured searches do not yet show a clear per-offering visibility gap against these competitors.';
        } else {
            $summary .= ' '.count($gaps).' sampled per-offering comparison'.(count($gaps) === 1 ? '' : 's').' show'.(count($gaps) === 1 ? 's' : '').' another business appearing in the top three more often.';
        }

        return [
            'summary' => $summary,
            'strengths' => [],
            'investigations' => collect($gaps)->map(fn (array $gap): array => [
                'offering' => $gap['offering'],
                'keyword' => $gap['keyword'],
                'question' => 'Why does '.$gap['competitor'].' appear in the top three more often than this business for "'.$gap['keyword'].'"?',
            ])->take(5)->values()->all(),
            'mode' => 'deterministic',
        ];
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
     * The single authoritative competitor list used by report presentation
     * and benchmarks. Legacy `competitor_comparison` rows are only used for
     * fields that were never observed in the new intelligence, such as an old
     * distance measurement; identities and relationships come from this list.
     *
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
     * Confirmed offerings that were not measured on any scanned keyword.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $serviceInventory
     * @return array<int, array<string, mixed>>
     */
    private function unmeasuredOfferings(array $business, array $searchVisibility, array $serviceInventory = []): array
    {
        $inventory = $serviceInventory !== [] ? $serviceInventory : (array) data_get($business, 'service_inventory', []);
        $confirmed = collect((array) ($inventory['confirmed_offerings'] ?? []))
            ->filter(fn (array $offering): bool => filled($offering['name'] ?? null) || filled($offering['id'] ?? null))
            ->map(fn (array $offering): array => [
                'offering' => (string) ($offering['name'] ?? $offering['id'] ?? ''),
                'offering_id' => (string) ($offering['id'] ?? $this->normalize((string) ($offering['name'] ?? ''))),
            ])
            ->values();

        if ($confirmed->isEmpty()) {
            return [];
        }

        $keywords = collect((array) ($searchVisibility['geographic'] ?? []))
            ->pluck('keyword')
            ->map(fn (mixed $keyword): string => $this->normalize((string) $keyword))
            ->filter()
            ->unique()
            ->values();
        $measuredOfferingIds = collect();

        foreach ($inventory['service_keyword_intelligence']['by_keyword'] ?? [] as $link) {
            if (is_array($link) && $keywords->contains($this->normalize((string) ($link['keyword'] ?? '')))) {
                $measuredOfferingIds[] = (string) ($link['service_key'] ?? '');
            }
        }

        $measured = $measuredOfferingIds->unique()->values();

        return $confirmed
            ->reject(fn (array $offering): bool => $measured->contains($offering['offering_id']))
            ->values()
            ->all();
    }

    /**
     * A factual, deterministic summary. AI-generated wording can overstate
     * small sampled differences, so the customer-facing headline is composed
     * only from code-owned counts and shares.
     *
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, internal: array<int, array<string, mixed>>, co_located: array<int, array<string, mixed>>}  $discovered
     * @param  array<int, array<string, mixed>>  $gaps
     * @param  array<int, array<string, mixed>>  $keywordComparisons
     * @param  array<int, array<string, mixed>>  $profileComparisons
     */
    private function deterministicSummary(
        array $business,
        array $discovered,
        array $gaps,
        array $keywordComparisons,
        array $profileComparisons,
    ): string {
        $businessName = (string) ($business['business_name'] ?? 'this business');
        $directCount = count($discovered['direct']);
        $serviceCount = count($discovered['service_specific']);
        $internalCount = count($discovered['internal'] ?? []);
        $branchCount = count($discovered['branches'] ?? []);
        $validPoints = collect($keywordComparisons)->sum(fn (array $row): int => (int) ($row['valid_points'] ?? 0));
        $sentences = [];

        if ($directCount > 0 || $serviceCount > 0) {
            $parts = [];

            if ($directCount > 0) {
                $parts[] = $directCount.' same-category business'.($directCount === 1 ? '' : 'es');
            }

            if ($serviceCount > 0) {
                $parts[] = $serviceCount.' related-category business'.($serviceCount === 1 ? '' : 'es');
            }

            $sentences[] = 'In the sampled Google Maps searches I separated '.implode(' and ', $parts).'.';
        } else {
            $sentences[] = 'The sampled Google Maps searches did not surface a clear same-category or related-category competitor.';
        }

        if ($internalCount > 0) {
            $sentences[] = $internalCount.' listing'.($internalCount === 1 ? '' : 's').' belonging to this business or a listed competitor '.($internalCount === 1 ? 'was' : 'were').' kept out of the competitor counts.';
        }

        if ($branchCount > 0) {
            $sentences[] = $branchCount.' other location'.($branchCount === 1 ? '' : 's').' of this business '.($branchCount === 1 ? 'was' : 'were').' also kept separate.';
        }

        if ($gaps !== []) {
            $strongest = collect($gaps)->sortByDesc(fn (array $gap): float => (float) $gap['competitor_top_three_share'] - (float) $gap['target_top_three_share'])->first();
            $sentences[] = 'The largest measured top-three gap was for "'.$strongest['offering'].'" on "'.$strongest['keyword'].'": '.$strongest['competitor'].' appeared in the top three in '.$strongest['competitor_top_three_share'].'% of sampled points versus '.$strongest['target_top_three_share'].'% for '.$businessName.'.';
        } else {
            $clearestKeywordLead = collect($keywordComparisons)
                ->map(function (array $comparison): ?array {
                    $targetShare = is_numeric($comparison['target']['top_three_share'] ?? null)
                        ? (float) $comparison['target']['top_three_share']
                        : null;
                    $leader = collect($comparison['leading_competitors'] ?? [])
                        ->filter(fn (array $row): bool => is_numeric($row['top_three_share'] ?? null))
                        ->sortByDesc(fn (array $row): float => (float) $row['top_three_share'])
                        ->first();

                    if ($targetShare === null || $leader === null || (float) $leader['top_three_share'] <= $targetShare) {
                        return null;
                    }

                    return [
                        'keyword' => (string) ($comparison['keyword'] ?? ''),
                        'competitor' => (string) ($leader['name'] ?? ''),
                        'competitor_share' => (float) $leader['top_three_share'],
                        'target_share' => $targetShare,
                    ];
                })
                ->filter()
                ->sortByDesc(fn (array $row): float => $row['competitor_share'] - $row['target_share'])
                ->first();

            if ($clearestKeywordLead !== null) {
                $sentences[] = 'The clearest sampled search where another business led the top three was "'.$clearestKeywordLead['keyword'].'" ('.$clearestKeywordLead['competitor'].' in '.$clearestKeywordLead['competitor_share'].'% of points versus '.$clearestKeywordLead['target_share'].'% for '.$businessName.'), but that search was not linked to a confirmed offering.';
            } else {
                $sentences[] = 'The sampled comparisons did not show a competitor ahead of '.$businessName.' in the top three on any measured search.';
            }
        }

        if ($validPoints > 0) {
            $sentences[] = 'These figures come from '.count($keywordComparisons).' sampled search'.(count($keywordComparisons) === 1 ? '' : 'es').' and '.$validPoints.' valid coordinate observations in total. They are Google Maps samples, not Local Pack positions, and they do not prove that any one profile field causes a ranking difference.';
        }

        return implode(' ', $sentences);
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

    private function relationship(
        string $targetCategory,
        string $candidateCategory,
        array $targetServices = [],
        array $candidateServices = [],
        array $row = [],
        array $business = [],
        bool $campusAnchor = false,
    ): string {
        if (($row['relationship'] ?? null) === 'branch') {
            return 'branch';
        }

        if ($this->internalDepartment($business, $row, $campusAnchor)) {
            return 'internal';
        }

        if ($this->coLocated($business, $row)) {
            return 'co_located';
        }

        $categoryOverlap = $this->categoryOverlap($targetCategory, $candidateCategory);

        if ($targetCategory !== '' && $targetCategory === $candidateCategory) {
            return 'direct';
        }

        $serviceOverlap = $this->offeringOverlap($targetServices, $candidateServices);

        if ($serviceOverlap > 0 && $categoryOverlap >= 0.34) {
            return 'direct';
        }

        if ($serviceOverlap > 0 || $categoryOverlap >= 0.34) {
            return 'service_specific';
        }

        return 'search_result';
    }

    /**
     * An internal department or attraction belongs to the audited business
     * even when it has its own public listing. This uses public website
     * evidence first, then the business name as a secondary signal. A
     * same-name listing with a different stable identifier is a branch, not
     * an internal department.
     */
    private function internalDepartment(array $business, array $row, bool $campusAnchor = false): bool
    {
        $businessName = $this->normalize((string) ($business['business_name'] ?? ''));
        $rowName = $this->normalize((string) ($row['name'] ?? ''));

        if ($businessName === '' || $rowName === '') {
            return false;
        }

        $businessDomain = $this->websiteDomain((string) ($business['website'] ?? ''));
        $rowWebsite = (string) ($row['website'] ?? '');
        $rowDomain = CompetitorIdentity::websiteDomain($rowWebsite) ?? $this->websiteDomain((string) ($row['domain'] ?? ''));

        if ($businessDomain !== null && $rowDomain !== null && $businessDomain === $rowDomain) {
            return true;
        }

        // "Fitness at Lincoln Park Zoo" is an internal listing of "Lincoln
        // Park Zoo"; an exact same-name row is handled as a branch earlier.
        if ($businessName !== $rowName && mb_strlen($businessName) >= 8 && str_contains($rowName, $businessName)) {
            return true;
        }

        return $campusAnchor && $this->sameCategoryOnCampus($business, $row);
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

    /**
     * Token overlap between two category labels, normalised to a 0..1 score.
     */
    private function categoryOverlap(string $target, string $candidate): float
    {
        $target = $this->categoryTokens($target);
        $candidate = $this->categoryTokens($candidate);

        if ($target === [] || $candidate === []) {
            return 0.0;
        }

        $shared = count(array_intersect($target, $candidate));

        return round($shared / max(1, min(count($target), count($candidate))), 3);
    }

    /**
     * @return array<int, string>
     */
    private function categoryTokens(string $category): array
    {
        $stop = ['and', 'the', 'of', 'for', 'a', 'an'];

        return collect(preg_split('/[\s&\/-]+/u', $this->normalize($category)) ?: [])
            ->map(fn (string $token): string => Str::singular($token))
            ->reject(fn (string $token): bool => mb_strlen($token) < 3 || in_array($token, $stop, true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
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
     * @param  array<string, mixed>  $searchVisibility
     * @return array<string, mixed>
     */
    private function measurementBasis(array $searchVisibility): array
    {
        $scans = (array) ($searchVisibility['geographic'] ?? []);

        return [
            'scans' => count($scans),
            'keywords' => array_values(array_unique(array_map(fn (array $scan): string => (string) ($scan['keyword'] ?? ''), $scans))),
            'valid_cells' => collect($scans)->sum(fn (array $scan): int => collect((array) ($scan['points'] ?? []))->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure')->count()),
            'surface' => 'Google Maps sampled coordinate observations',
        ];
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

    /**
     * Fill empty identity and profile fields on an already-keyed competitor
     * row from a later observation. Counts are accumulated separately so they
     * are never overwritten by this method.
     *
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
