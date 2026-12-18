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

    public const RULES_VERSION = 'competitor-v1';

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

        $probe = $this->probe(
            [...$business, 'service_inventory' => $serviceInventory],
            $comparison,
            $searchVisibility,
            $searchDemand,
        );
        $gaps = $this->serviceGaps($probe, $business, $discovered, $searchVisibility, $searchDemand);
        $input = $this->input($business, $comparison, $searchVisibility, $searchDemand);
        $interpretation = $this->interpret($business, $searchVisibility, $discovered, $gaps);

        return [
            ...$interpretation,
            'direct' => $this->publicRows($discovered['direct']),
            'service_specific' => $this->publicRows($discovered['service_specific']),
            'search_result' => $this->publicRows($discovered['search_result']),
            'gaps' => $gaps,
            'measurement_basis' => $this->measurementBasis($searchVisibility),
            'input_fingerprint' => app(IntelligenceVersions::class)->fingerprint($input),
        ];
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $priorIntelligence
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}
     */
    private function inheritProfiles(array $discovered, array $priorIntelligence): array
    {
        $profiles = [];

        foreach (['direct', 'service_specific', 'search_result'] as $bucket) {
            foreach ((array) ($priorIntelligence[$bucket] ?? []) as $row) {
                if (is_array($row['profile'] ?? null)) {
                    $profiles[$this->competitorKey($row)] = $row['profile'];
                }
            }
        }

        foreach (['direct', 'service_specific', 'search_result'] as $bucket) {
            foreach ($discovered[$bucket] as $index => $row) {
                $profile = $profiles[$this->competitorKey($row)] ?? null;
                $discovered[$bucket][$index]['profile'] = $profile;
                $discovered[$bucket][$index]['profile_status'] = $profile === null ? null : 'observed';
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
    public function input(array $business, array $comparison, array $searchVisibility, array $searchDemand): array
    {
        $competitors = collect((array) ($comparison['competitors'] ?? []))
            ->map(fn (array $competitor): array => Arr::only($competitor, [
                'name', 'place_id', 'cid', 'category', 'rating', 'review_count', 'sampled_best_position',
            ]))
            ->values()
            ->all();

        return [
            'business' => Arr::only($business, ['business_name', 'category', 'address', 'place_id', 'cid']),
            'comparison_competitors' => $competitors,
            'scan_competitors' => collect((array) ($searchVisibility['geographic'] ?? []))
                ->map(fn (array $scan): array => [
                    'keyword' => (string) ($scan['keyword'] ?? ''),
                    'competitors' => (array) ($scan['competitors'] ?? []),
                ])
                ->values()
                ->all(),
            'service_inventory' => $this->visibility->offeringRanking($this->probe($business, $comparison, $searchVisibility, $searchDemand)),
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $comparison
     * @param  array<string, mixed>  $searchVisibility
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}
     */
    public function discover(array $business, array $comparison, array $searchVisibility): array
    {
        $rows = [];

        foreach ((array) ($searchVisibility['geographic'] ?? []) as $scan) {
            foreach ((array) ($scan['competitors'] ?? []) as $competitor) {
                if ($this->sameBusiness($business, $competitor) || blank($competitor['name'] ?? null)) {
                    continue;
                }

                $key = filled($competitor['place_id'] ?? null)
                    ? 'p:'.$competitor['place_id']
                    : 'n:'.$this->normalize((string) $competitor['name']).'|'.$this->normalize((string) ($competitor['address'] ?? ''));
                $rows[$key] ??= [
                    'name' => (string) $competitor['name'],
                    'address' => (string) ($competitor['address'] ?? ''),
                    'place_id' => $competitor['place_id'] ?? null,
                    'cid' => $competitor['cid'] ?? null,
                    'category' => (string) ($competitor['category'] ?? ''),
                    'rating' => is_numeric($competitor['rating'] ?? null) ? (float) $competitor['rating'] : null,
                    'review_count' => is_numeric($competitor['review_count'] ?? null) ? (int) $competitor['review_count'] : null,
                    'top_three_cells' => 0,
                    'top_ten_cells' => 0,
                    'keywords' => [],
                ];
                $rows[$key]['top_three_cells'] += (int) ($competitor['top_three_cells'] ?? 0);
                $rows[$key]['top_ten_cells'] += (int) ($competitor['top_ten_cells'] ?? 0);
                $rows[$key]['keywords'][] = (string) ($scan['keyword'] ?? '');
            }
        }

        foreach ((array) ($comparison['competitors'] ?? []) as $competitor) {
            $key = filled($competitor['place_id'] ?? null)
                ? 'p:'.$competitor['place_id']
                : 'n:'.$this->normalize((string) ($competitor['name'] ?? '')).'|'.$this->normalize((string) ($competitor['address'] ?? ''));

            if (isset($rows[$key]) || blank($competitor['name'] ?? null)) {
                continue;
            }

            $rows[$key] = [
                'name' => (string) $competitor['name'],
                'address' => (string) ($competitor['address'] ?? ''),
                'place_id' => $competitor['place_id'] ?? null,
                'cid' => $competitor['cid'] ?? null,
                'category' => (string) ($competitor['category'] ?? ''),
                'rating' => is_numeric($competitor['rating'] ?? null) ? (float) $competitor['rating'] : null,
                'review_count' => is_numeric($competitor['review_count'] ?? null) ? (int) $competitor['review_count'] : null,
                'top_three_cells' => 0,
                'top_ten_cells' => 0,
                'keywords' => (array) ($competitor['queries'] ?? []),
                'distance_meters' => $competitor['distance_meters'] ?? null,
            ];
        }

        $targetCategory = $this->normalize((string) ($business['category'] ?? ''));

        return collect($rows)
            ->map(function (array $row) use ($targetCategory): array {
                $row['keywords'] = array_values(array_unique((array) $row['keywords']));
                $row['relationship'] = $this->relationship($targetCategory, $this->normalize((string) $row['category']));

                return $row;
            })
            ->sortByDesc(fn (array $row): int => $row['top_three_cells'] * 1000 + $row['top_ten_cells'] * 10)
            ->pipe(fn (Collection $rows): array => [
                'direct' => $rows->where('relationship', 'direct')->values()->all(),
                'service_specific' => $rows->where('relationship', 'service_specific')->values()->all(),
                'search_result' => $rows->where('relationship', 'search_result')->values()->all(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}  $discovered
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}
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
        $limit = max(0, (int) config('services.prospect_intelligence.competitor_enrichment_limit', 5));
        $candidates = collect([...$discovered['direct'], ...$discovered['service_specific']])
            ->filter(fn (array $competitor): bool => filled($competitor['place_id'] ?? null) || filled($competitor['cid'] ?? null))
            ->values()
            ->all();

        foreach (array_slice($candidates, 0, $limit) as $index => $competitor) {
            $key = $this->competitorKey($competitor);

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
            'description_present' => filled($item['description'] ?? null),
            'website_present' => filled($item['url'] ?? $item['website'] ?? null),
            'phone_present' => filled($item['phone'] ?? null),
            'hours_present' => filled(data_get($item, 'work_time.work_hours.timetable', $item['work_hours'] ?? null)),
            'rating' => is_numeric($rating['value'] ?? $item['rating'] ?? null) ? (float) ($rating['value'] ?? $item['rating']) : null,
            'review_count' => is_numeric($rating['votes_count'] ?? $item['votes_count'] ?? null) ? (int) ($rating['votes_count'] ?? $item['votes_count']) : null,
            'total_photos' => is_numeric($item['total_photos'] ?? null) ? (int) $item['total_photos'] : null,
            'place_id' => filled($item['place_id'] ?? null) ? (string) $item['place_id'] : null,
            'cid' => filled($item['cid'] ?? null) ? (string) $item['cid'] : null,
            'observed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}  $discovered
     * @param  array<string, mixed>  $competitor
     * @param  array<string, mixed>|null  $profile
     * @return array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}
     */
    private function applyProfile(array $discovered, array $competitor, ?array $profile): array
    {
        $key = $this->competitorKey($competitor);

        foreach (['direct', 'service_specific', 'search_result'] as $bucket) {
            foreach ($discovered[$bucket] as $index => $row) {
                if ($this->competitorKey($row) === $key) {
                    $discovered[$bucket][$index]['profile'] = $profile;
                    $discovered[$bucket][$index]['profile_status'] = $profile === null ? 'unavailable' : 'observed';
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

                    $match = $allCompetitors->first(fn (array $row): bool => $this->competitorKey($row) === $this->competitorKey($competitor));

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
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}  $discovered
     * @param  array<int, array<string, mixed>>  $gaps
     * @return array<string, mixed>
     */
    private function interpret(array $business, array $searchVisibility, array $discovered, array $gaps): array
    {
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
            'direct_competitors' => json_encode($this->publicRows($discovered['direct']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'service_specific_competitors' => json_encode($this->publicRows($discovered['service_specific']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'search_result_competitors' => json_encode($this->publicRows($discovered['search_result']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'service_gaps' => json_encode($gaps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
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
     * @param  array{direct: array<int, array<string, mixed>>, service_specific: array<int, array<string, mixed>>, search_result: array<int, array<string, mixed>>}  $discovered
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
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $item
     */
    private function sameBusiness(array $business, array $item): bool
    {
        if (filled($business['place_id'] ?? null) && filled($item['place_id'] ?? null)) {
            return hash_equals((string) $business['place_id'], (string) $item['place_id']);
        }
        if (filled($business['cid'] ?? null) && filled($item['cid'] ?? null)) {
            return hash_equals((string) $business['cid'], (string) $item['cid']);
        }

        return $this->normalize((string) ($business['business_name'] ?? '')) === $this->normalize((string) ($item['name'] ?? ''))
            && $this->normalize((string) ($business['address'] ?? '')) === $this->normalize((string) ($item['address'] ?? ''));
    }

    private function relationship(string $targetCategory, string $candidateCategory): string
    {
        if ($targetCategory === '' || $candidateCategory === '') {
            return 'search_result';
        }

        if ($targetCategory === $candidateCategory) {
            return 'direct';
        }

        $tokens = fn (string $category): array => array_values(array_filter(
            explode(' ', $category),
            fn (string $token): bool => mb_strlen($token) > 2,
        ));
        $target = $tokens($targetCategory);
        $candidate = $tokens($candidateCategory);

        return array_intersect($target, $candidate) !== [] ? 'service_specific' : 'search_result';
    }

    /**
     * @param  array<string, mixed>  $competitor
     */
    private function competitorKey(array $competitor): string
    {
        return filled($competitor['place_id'] ?? null)
            ? 'p:'.$competitor['place_id']
            : 'n:'.$this->normalize((string) ($competitor['name'] ?? '')).'|'.$this->normalize((string) ($competitor['address'] ?? ''));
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
}
