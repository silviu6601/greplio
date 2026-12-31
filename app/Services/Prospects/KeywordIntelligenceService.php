<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Business-specific commercial keyword intelligence.
 *
 * The portfolio is built from two sources: AI-generated customer-search
 * candidates (hypotheses that are always validated before use) and DataForSEO
 * Labs keyword candidates (provider suggestions, never approved keywords).
 * Every candidate receives a semantic classification with a stable identifier,
 * classifications are validated against verified business facts, and the
 * portfolios are split by purpose. Demand is measured separately for country
 * and city scope. Nothing is accepted into the acquisition portfolio unless a
 * complete, grounded semantic assessment supports it and the term does not
 * require owner confirmation.
 */
class KeywordIntelligenceService
{
    /**
     * Maximum candidates sent to the AI classification call. Provider returns
     * at most 40 items; AI-generated candidates are prioritised ahead of raw
     * provider volume so no provider candidate is silently approved without
     * assessment. Any overflow is marked unclassified and excluded.
     */
    public const CLASSIFICATION_SET_LIMIT = 40;

    public const GEO_TRACKING_LIMIT = 3;

    /**
     * Candidates classified per AI call. Twenty records per call keeps the
     * structured response comfortably inside the output-token budget, so a
     * crowded 40-candidate classification set cannot produce a truncated or
     * invalid response.
     */
    public const CLASSIFICATION_BATCH_SIZE = 20;

    /** Bumped when the classification rules below change. */
    public const RULES_VERSION = 3;

    /**
     * Actual seeds, parameters, result counts and provider costs of the current
     * research run, retained with the portfolio so it can be inspected.
     *
     * @var array<string, mixed>
     */
    private array $research = [];

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
        private readonly QueryTaxonomy $taxonomy,
    ) {}

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, string|array<string, mixed>>  $aiGeneratedQueries
     * @return array<string, mixed>
     */
    public function buildPortfolio(
        array $business,
        string $locality,
        string $country,
        string $language,
        string $reference,
        array $aiGeneratedQueries = [],
    ): array {
        $cacheKey = $this->portfolioCacheKey($business, $locality, $country, $language, $aiGeneratedQueries);
        $cached = $cacheKey === null ? null : Cache::get($cacheKey);

        if (is_array($cached)) {
            if (isset($cached['research'])) {
                $cached['research']['provider_cost_usd'] = 0.0;
            }

            return $cached;
        }

        $result = $this->buildPortfolioFresh($business, $locality, $country, $language, $reference, $aiGeneratedQueries);

        if ($cacheKey !== null && ($result['status'] ?? null) === 'available') {
            Cache::put($cacheKey, $result, (int) config('services.prospect_intelligence.keyword_cache_ttl_seconds', 86400));
        }

        return $result;
    }

    /**
     * Assess retained research again with the current rules. The searches and
     * their measured demand are reused; no provider is called. The stored
     * assessment is kept when a new one cannot be produced.
     *
     * @param  array<string, mixed>  $demand
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function reclassify(array $demand, array $business, string $locality, string $country, string $language): array
    {
        $stored = [];

        foreach (['acquisition_keywords', 'informational_topics', 'candidate_services', 'own_brand_keywords', 'competitor_brand_keywords', 'rejected_candidates'] as $group) {
            foreach ((array) ($demand[$group] ?? []) as $row) {
                $keyword = trim((string) ($row['keyword'] ?? ''));

                if ($keyword !== '') {
                    $stored[$this->canonicalKeyword($keyword)] ??= (array) $row;
                }
            }
        }

        if ($stored === []) {
            return $demand;
        }

        $candidates = array_values(array_map(fn (array $row): array => [
            'keyword' => (string) $row['keyword'],
            'intent' => (string) ($row['intent'] ?? 'unknown'),
            'search_volume_national' => $row['search_volume_national'] ?? null,
            'discovery_evidence' => [],
            'provenance' => 'provider',
            'is_another_language' => false,
            'detected_language' => '',
        ], $stored));
        $assessed = $this->classify($candidates, $business, $locality, $country, $language);

        if (($assessed['intelligence']['mode'] ?? '') !== 'adaptive') {
            return $demand;
        }

        $portfolios = $this->taxonomy->reassess($this->portfolios($assessed['candidates']), $business, $locality);
        $portfolios = $this->filterCandidateServices($portfolios, $business);
        // The provider's actual local demand is attached after AI interpretation, so
        // classification never overwrites a measured value with a null or a guess.
        $portfolios = $this->withStoredDemand($portfolios, $stored);
        $acquisition = $this->prioritize($portfolios['acquisition_keywords'], $business, $locality);
        [$acquisition, $duplicateRows] = $this->collapseAcquisition($acquisition, $business, $locality);
        $portfolios['acquisition_keywords'] = $acquisition;

        if ($duplicateRows !== []) {
            $portfolios['rejected_candidates'] = [...(array) ($portfolios['rejected_candidates'] ?? []), ...$duplicateRows];
        }

        $portfolios['service_keyword_intelligence'] = $this->serviceKeywordIntelligence($portfolios, $business);
        $hasIncomplete = collect($assessed['candidates'])
            ->contains(fn (array $candidate): bool => ($candidate['assessment_complete'] ?? false) !== true);
        $providerFailed = ($demand['status'] ?? '') === 'provider_failure';

        return [
            ...$demand,
            ...$portfolios,
            'status' => $this->portfolioStatus($assessed['intelligence'], $acquisition, $providerFailed, $hasIncomplete),
            'keywords' => $acquisition,
            'acquisition_keywords' => $acquisition,
            'geo_tracking_candidates' => $this->selectGeoTracking($acquisition, $business, $locality),
            'intelligence' => $assessed['intelligence'],
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, string|array<string, mixed>>  $aiGeneratedQueries
     * @return array<string, mixed>
     */
    private function buildPortfolioFresh(
        array $business,
        string $locality,
        string $country,
        string $language,
        string $reference,
        array $aiGeneratedQueries,
    ): array {
        $businessName = trim((string) ($business['business_name'] ?? ''));
        $this->research = ['requests' => [], 'provider_cost_usd' => 0.0, 'local_candidates' => []];
        $provider = $this->providerCandidates($business, $country, $language, $locality, $aiGeneratedQueries);
        $providerFailed = isset($provider[0]['provider_failure']);
        $local = $this->localCandidates($business, $locality, $language);
        $this->research['local_candidates'] = array_column($local, 'query');

        $candidates = $this->mergeCandidates(
            [...($providerFailed ? [] : $provider), ...$this->suggestionCandidates($business, $locality, $country, $language), ...$this->relatedCandidates($business, $locality, $country, $language)],
            [...$this->normalizeGeneratedQueries($aiGeneratedQueries), ...$this->normalizeGeneratedQueries($local)],
        );

        if ($candidates === []) {
            return $this->emptyPortfolio(
                $providerFailed
                    ? 'Keyword research was temporarily unavailable because the search provider did not respond.'
                    : 'No keyword candidates were available for this business.',
                $providerFailed ? 'provider_failure' : 'insufficient_evidence',
            );
        }

        $assessed = $this->classify($candidates, $business, $locality, $country, $language);
        $portfolios = $this->taxonomy->reassess($this->portfolios($assessed['candidates']), $business, $locality);
        $portfolios = $this->filterCandidateServices($portfolios, $business);
        // One volume request covers acquisition, brand and candidate-service terms alike,
        // so the actual local measurements survive into every portfolio group.
        $volumeRows = [
            ...$portfolios['acquisition_keywords'],
            ...$portfolios['own_brand_keywords'],
            ...$portfolios['candidate_services'],
        ];
        $localVolumes = $this->fetchLocalVolumes(array_column($volumeRows, 'keyword'), $locality, $country, $language);
        $portfolios = $this->withLocalVolumes($portfolios, $localVolumes);
        $acquisition = $this->prioritize($portfolios['acquisition_keywords'], $business, $locality);
        [$acquisition, $duplicateRows] = $this->collapseAcquisition($acquisition, $business, $locality);
        $portfolios['acquisition_keywords'] = $acquisition;

        if ($duplicateRows !== []) {
            $portfolios['rejected_candidates'] = [...(array) ($portfolios['rejected_candidates'] ?? []), ...$duplicateRows];
        }

        $portfolios['service_keyword_intelligence'] = $this->serviceKeywordIntelligence($portfolios, $business);
        $portfolios['research_candidates'] = array_map(
            fn (array $candidate): array => $this->cleanKeyword($candidate),
            $assessed['candidates'],
        );
        $hasIncomplete = collect($assessed['candidates'])
            ->contains(fn (array $candidate): bool => ($candidate['assessment_complete'] ?? false) !== true);

        return [
            'scope' => 'Relevant commercial keyword candidates with separately measured country and city demand.',
            'status' => $this->portfolioStatus($assessed['intelligence'], $acquisition, $providerFailed, $hasIncomplete),
            'country' => $country,
            'language' => $language,
            'keywords' => $acquisition,
            'acquisition_keywords' => $acquisition,
            'informational_topics' => $portfolios['informational_topics'],
            'candidate_services' => $portfolios['candidate_services'],
            'own_brand_keywords' => $portfolios['own_brand_keywords'],
            'competitor_brand_keywords' => $portfolios['competitor_brand_keywords'],
            'rejected_candidates' => $portfolios['rejected_candidates'],
            'service_keyword_intelligence' => $portfolios['service_keyword_intelligence'],
            'research_candidates' => $portfolios['research_candidates'],
            'geo_tracking_candidates' => $this->selectGeoTracking($acquisition, $business, $locality),
            'intelligence' => $assessed['intelligence'],
            'research' => [...$this->research, 'observed_at' => now()->toIso8601String()],
            'limitations' => $this->limitations($businessName, $locality, $assessed['intelligence'], $providerFailed),
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, string|array<string, mixed>>  $aiGeneratedQueries
     * @return array<int, array<string, mixed>>
     */
    private function providerCandidates(array $business, string $country, string $language, string $locality = '', array $aiGeneratedQueries = []): array
    {
        $seeds = $this->seeds($business, $locality, $aiGeneratedQueries, $language);

        // Outside English, category ideas seeded with a city return that city's
        // unrelated searches. Phrase suggestions stay on the business category.
        if ($seeds === [] || ($language !== 'en' && $this->cityName($locality) !== '' && $this->localTerms($business, $language) !== [])) {
            return [];
        }

        $this->research['seeds'] = array_slice($seeds, 0, 10);

        try {
            $ideas = $this->once('keyword_ideas', [array_slice($seeds, 0, 10), $country, $language, 40], fn (): array => $this->client->keywordIdeasLive(
                array_slice($seeds, 0, 10),
                $country,
                $language,
                40,
                null,
                ['relevance,desc', 'keyword_info.search_volume,desc'],
            ));
        } catch (Throwable $exception) {
            return [['provider_failure' => mb_substr($exception->getMessage(), 0, 180)]];
        }

        $items = $this->flattenProviderItems($ideas['items'] ?? []);
        $this->recordRequest('dataforseo_labs/google/keyword_ideas', ['keywords' => array_slice($seeds, 0, 10), 'country' => $country, 'language' => $language, 'limit' => 40], count($items), $ideas['cost_usd'] ?? null);

        return $this->withoutCityNoise($this->normalizeProviderItems($items), $business, $locality, $seeds);
    }

    /**
     * A successful paid response is bought once per identical request, whether
     * the next caller is a retry, a concurrent job or a later rebuild.
     *
     * @param  array<int, mixed>  $parameters
     * @param  \Closure(): array<string, mixed>  $purchase
     * @return array<string, mixed>
     */
    private function once(string $endpoint, array $parameters, \Closure $purchase): array
    {
        if (! (bool) config('services.prospect_intelligence.keyword_cache_enabled', true)) {
            return $purchase();
        }

        $key = 'prospect:keyword-request:'.hash('sha256', (string) json_encode([$endpoint, $parameters], JSON_UNESCAPED_UNICODE));

        return Cache::lock($key.':lock', 120)->block(90, function () use ($key, $purchase): array {
            if (is_array($cached = Cache::get($key))) {
                return [...$cached, 'cost_usd' => 0.0, 'reused' => true];
            }

            // A thrown failure is not stored, so it can be retried.
            $response = $purchase();
            Cache::put($key, $response, (int) config('services.prospect_intelligence.keyword_cache_ttl_seconds', 86400));

            return $response;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $business
     * @param  array<int, string>  $seeds
     * @return array<int, array<string, mixed>>
     */
    private function withoutCityNoise(array $candidates, array $business, string $locality, array $seeds): array
    {
        $city = mb_strtolower(Str::ascii($this->cityName($locality)));

        if ($city === '') {
            return $candidates;
        }

        $seedWords = collect($seeds)
            ->flatMap(fn (string $seed): array => preg_split('/\s+/', mb_strtolower(Str::ascii($seed))) ?: [])
            ->filter(fn (string $word): bool => mb_strlen($word) >= 4 && ! str_contains($city, $word))
            ->unique()
            ->all();

        return array_values(array_filter($candidates, function (array $candidate) use ($business, $city, $seedWords): bool {
            $keyword = mb_strtolower(Str::ascii((string) ($candidate['keyword'] ?? '')));

            return ! str_contains($keyword, $city)
                || $this->taxonomy->mentionsBusiness($keyword, $business)
                || array_intersect(preg_split('/\s+/', $keyword) ?: [], $seedWords) !== [];
        }));
    }

    /**
     * Long-tail searches that actually contain the local phrase. Category
     * ideas alone return other cities and unrelated brands.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, array<string, mixed>>
     */
    private function suggestionCandidates(array $business, string $locality, string $country, string $language): array
    {
        $city = $this->cityName($locality);
        $terms = $this->localTerms($business, $language);

        if ($city === '' || $terms === []) {
            return [];
        }

        $candidates = [];

        foreach (array_slice($terms, 0, 2) as $term) {
            $seed = mb_strtolower($term.' '.Str::ascii($city));

            try {
                $response = $this->once('keyword_suggestions', [$seed, $country, $language, 30], fn (): array => $this->client->keywordSuggestionsLive($seed, $country, $language, 30));
            } catch (Throwable $exception) {
                $this->recordRequest('dataforseo_labs/google/keyword_suggestions', ['keyword' => $seed, 'error' => mb_substr($exception->getMessage(), 0, 160)], 0, null);

                continue;
            }

            $items = $this->flattenProviderItems($response['items'] ?? []);
            $this->recordRequest('dataforseo_labs/google/keyword_suggestions', ['keyword' => $seed, 'country' => $country, 'language' => $language, 'limit' => 30], count($items), $response['cost_usd'] ?? null);
            $candidates = [...$candidates, ...$this->normalizeProviderItems($items)];
        }

        return $candidates;
    }

    /**
     * "Searches related to" keywords for the top local seed. These are real
     * Google SERP-related searches, still country-scoped Labs data, and are
     * merged as provider evidence without overriding AI-generated discovery.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, array<string, mixed>>
     */
    private function relatedCandidates(array $business, string $locality, string $country, string $language): array
    {
        $city = $this->cityName($locality);
        $terms = $this->localTerms($business, $language);
        $seed = $terms === [] ? null : ($terms[0].($city !== '' ? ' '.Str::ascii($city) : ''));

        if ($seed === null || ! (bool) config('services.prospect_intelligence.keyword_related_enabled', true)) {
            return [];
        }

        try {
            $response = $this->once('related_keywords', [$seed, $country, $language, 40], fn (): array => $this->client->relatedKeywordsLive($seed, $country, $language, 1, 40));
        } catch (Throwable $exception) {
            $this->recordRequest('dataforseo_labs/google/related_keywords', ['keyword' => $seed, 'error' => mb_substr($exception->getMessage(), 0, 160)], 0, null);

            return [];
        }

        $items = $this->flattenProviderItems($response['items'] ?? []);
        $normalized = collect($items)
            ->map(fn (array $item): array => [
                'keyword' => trim((string) data_get($item, 'keyword_data.keyword', $item['keyword'] ?? '')),
                'intent' => (string) data_get($item, 'keyword_data.search_intent_info.main_intent', data_get($item, 'search_intent_info.main_intent', 'unknown')),
                'is_another_language' => (bool) data_get($item, 'keyword_data.keyword_properties.is_another_language', data_get($item, 'keyword_properties.is_another_language', false)),
                'detected_language' => (string) data_get($item, 'keyword_data.keyword_properties.detected_language', data_get($item, 'keyword_properties.detected_language', '')),
                'search_volume_national' => is_numeric(data_get($item, 'keyword_data.keyword_info.search_volume', data_get($item, 'keyword_info.search_volume')))
                    ? (int) data_get($item, 'keyword_data.keyword_info.search_volume', data_get($item, 'keyword_info.search_volume'))
                    : null,
                'provenance' => 'provider',
                'discovery_evidence' => [],
            ])
            ->filter(fn (array $candidate): bool => $candidate['keyword'] !== '')
            ->all();
        $this->recordRequest('dataforseo_labs/google/related_keywords', ['keyword' => $seed, 'country' => $country, 'language' => $language, 'depth' => 1, 'limit' => 40], count($normalized), $response['cost_usd'] ?? null);

        return array_values($this->withoutCityNoise($normalized, $business, $locality, [$seed]));
    }

    /**
     * Natural local-language searches built only from the verified category,
     * city and street name. They are hypotheses until demand is measured.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, array{query: string, supported_by: array<int, string>}>
     */
    private function localCandidates(array $business, string $locality, string $language): array
    {
        $city = $this->cityName($locality);
        $terms = $this->localTerms($business, $language);

        if (! config('services.prospect_intelligence.keyword_local_candidates', true) || $city === '' || $terms === []) {
            return [];
        }

        $area = $this->streetArea((string) ($business['address'] ?? ''));
        $singular = $terms[0];
        $phrases = $language === 'ro'
            ? [
                ...array_map(fn (string $term): string => "{$term} {$city}", $terms),
                "{$singular} aproape de mine",
                "{$singular} în apropiere",
                ...($area === null ? [] : [...array_map(fn (string $term): string => "{$term} {$area} {$city}", $terms), "{$singular} în {$area}"]),
            ]
            : [...array_map(fn (string $term): string => "{$term} in {$city}", $terms), "{$singular} near me", $area === null ? null : "{$singular} near {$area} {$city}"];

        return array_map(
            fn (string $phrase): array => ['query' => mb_strtolower($phrase), 'supported_by' => ['category', 'address']],
            array_values(array_filter($phrases)),
        );
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function localTerms(array $business, string $language): array
    {
        $category = mb_strtolower((string) $this->categoryKey($business));

        if ($category === '') {
            return [];
        }

        if ($language === 'en') {
            return [$category];
        }

        return [
            'ro' => ['bar' => ['bar', 'baruri'], 'restaurant' => ['restaurant', 'restaurante'], 'coffee shop' => ['cafenea', 'cafenele']],
        ][$language][$category] ?? [];
    }

    private function streetArea(string $address): ?string
    {
        return preg_match('/(?:^|,)\s*(?:Bulevardul|Bd\.?|Strada|Str\.?|Calea|Șoseaua|Soseaua|Aleea)\s+([^,\d]+)/iu', $address, $matches) === 1
            ? trim($matches[1])
            : null;
    }

    private function cityName(string $locality): string
    {
        return trim((string) Str::before(trim($locality), ','));
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function recordRequest(string $endpoint, array $parameters, int $results, mixed $cost): void
    {
        $this->research['requests'][] = ['endpoint' => $endpoint, 'parameters' => $parameters, 'results' => $results, 'cost_usd' => is_numeric($cost) ? (float) $cost : null];
        $this->research['provider_cost_usd'] = round((float) ($this->research['provider_cost_usd'] ?? 0) + (is_numeric($cost) ? (float) $cost : 0.0), 6);
    }

    /**
     * @param  array<int, string|array<string, mixed>>  $queries
     * @return array<int, array<string, mixed>>
     */
    private function normalizeGeneratedQueries(array $queries): array
    {
        return collect($queries)
            ->map(function (string|array $item): array {
                if (is_string($item)) {
                    return [
                        'keyword' => trim($item),
                        'intent' => 'unknown',
                        'discovery_evidence' => [],
                    ];
                }

                return [
                    'keyword' => trim((string) ($item['query'] ?? $item['keyword'] ?? '')),
                    'intent' => (string) ($item['intent'] ?? 'unknown'),
                    'discovery_evidence' => array_values(array_map('strval', (array) ($item['supported_by'] ?? []))),
                ];
            })
            ->filter(fn (array $candidate): bool => $candidate['keyword'] !== '')
            ->map(fn (array $candidate): array => $candidate + [
                'provenance' => 'ai_generated',
                'is_another_language' => false,
                'detected_language' => '',
                'search_volume_national' => null,
            ])
            ->values()
            ->all();
    }

    /**
     * Merge generated and provider candidates while preserving complementary
     * evidence. A generated candidate keeps its discovery provenance and, when
     * the provider supplies the same term, absorbs measured national volume,
     * provider intent and language information instead of discarding it.
     *
     * @param  array<int, array<string, mixed>>  $provider
     * @param  array<int, array<string, mixed>>  $generated
     * @return array<int, array<string, mixed>>
     */
    private function mergeCandidates(array $provider, array $generated): array
    {
        if (isset($provider[0]['provider_failure'])) {
            $provider = [];
        }

        $merged = [];
        $index = [];

        foreach ([...$generated, ...$provider] as $candidate) {
            $key = $this->canonicalKeyword((string) ($candidate['keyword'] ?? ''));

            if ($key === '') {
                continue;
            }

            if (! isset($index[$key])) {
                $index[$key] = count($merged);
                $merged[] = $candidate;

                continue;
            }

            $position = $index[$key];
            $merged[$position] = $this->mergeCandidateEvidence($merged[$position], $candidate);
        }

        return array_values($merged);
    }

    /**
     * @param  array<string, mixed>  $primary
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeCandidateEvidence(array $primary, array $incoming): array
    {
        if (($incoming['provenance'] ?? null) === 'provider') {
            $primary['provider_matched'] = true;

            if (($primary['search_volume_national'] ?? null) === null && is_numeric($incoming['search_volume_national'] ?? null)) {
                $primary['search_volume_national'] = (int) $incoming['search_volume_national'];
            }

            if (($primary['intent'] ?? 'unknown') === 'unknown' && filled($incoming['intent'] ?? null)) {
                $primary['intent'] = (string) $incoming['intent'];
            }

            if (! empty($incoming['is_another_language'])) {
                $primary['is_another_language'] = (bool) $incoming['is_another_language'];
            }

            if (filled($incoming['detected_language'] ?? null)) {
                $primary['detected_language'] = (string) $incoming['detected_language'];
            }
        }

        $primary['discovery_evidence'] = array_values(array_unique(array_merge(
            array_map('strval', (array) ($primary['discovery_evidence'] ?? [])),
            array_map('strval', (array) ($incoming['discovery_evidence'] ?? [])),
        )));

        return $primary;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flattenProviderItems(array $items): array
    {
        return collect($items)
            ->flatMap(fn (array $item): array => (array) ($item['items'] ?? []))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizeProviderItems(array $items): array
    {
        return collect($items)
            ->map(fn (array $item): array => [
                'keyword' => trim((string) ($item['keyword'] ?? '')),
                'intent' => (string) data_get($item, 'search_intent_info.main_intent', 'unknown'),
                'is_another_language' => (bool) data_get($item, 'keyword_properties.is_another_language', false),
                'detected_language' => (string) data_get($item, 'keyword_properties.detected_language', ''),
                'search_volume_national' => is_numeric(data_get($item, 'keyword_info.search_volume'))
                    ? (int) data_get($item, 'keyword_info.search_volume')
                    : null,
                'provenance' => 'provider',
                'discovery_evidence' => [],
            ])
            ->filter(fn (array $candidate): bool => $candidate['keyword'] !== '')
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $business
     * @return array{candidates: array<int, array<string, mixed>>, intelligence: array<string, mixed>}
     */
    private function classify(array $candidates, array $business, string $locality, string $country, string $language): array
    {
        $businessName = trim((string) ($business['business_name'] ?? ''));
        $factIds = $this->validFactIds($business);
        $deterministic = [];
        $semantic = [];

        foreach ($candidates as $candidate) {
            $key = $this->canonicalKeyword((string) $candidate['keyword']);
            $excluded = $this->deterministicExclusion($candidate, $businessName);

            if ($excluded !== null) {
                $deterministic[$key] = $excluded;
            } else {
                $semantic[$key] = $candidate;
            }
        }

        $city = mb_strtolower(Str::ascii($this->cityName($locality)));
        // Searches that name what the business is come before broad city noise,
        // so the bounded classification set is not spent on unrelated terms.
        $crowded = count($semantic) > self::CLASSIFICATION_SET_LIMIT;
        $rank = fn (array $candidate): int => (
            ($candidate['provenance'] === 'ai_generated' ? 1_000_000_000 : 0)
            + ($crowded && $this->taxonomy->mentionsBusiness((string) $candidate['keyword'], $business) ? 100_000_000 : 0)
            + ($city !== '' && str_contains(mb_strtolower(Str::ascii((string) $candidate['keyword'])), $city) ? 10_000_000 : 0)
            + min((int) ($candidate['search_volume_national'] ?? 0), 9_999_999)
        );
        // Generated business-specific and local candidates are guaranteed a
        // classification slot before broad provider suggestions when the set is
        // crowded. This keeps "near me" and neighbourhood terms from being
        // silently dropped from the bounded classification call.
        $generatedSemantic = collect($semantic)
            ->where('provenance', 'ai_generated')
            ->sortByDesc($rank)
            ->values();
        $providerSemantic = collect($semantic)
            ->where('provenance', '!=', 'ai_generated')
            ->sortByDesc($rank)
            ->values();
        $ordered = $generatedSemantic->concat($providerSemantic)->values()->all();
        $classifiedSet = array_slice($ordered, 0, self::CLASSIFICATION_SET_LIMIT);
        $classifiedKeys = collect($classifiedSet)->mapWithKeys(fn (array $candidate): array => [
            $this->canonicalKeyword((string) $candidate['keyword']) => true,
        ])->all();

        $ai = $this->aiClassification($classifiedSet, $business, $locality, $country, $language);
        $aiByKey = [];
        $duplicateKeys = [];
        $inventedIds = 0;
        $seenIds = [];

        if ($ai['mode'] === 'adaptive') {
            foreach ((array) ($ai['classifications'] ?? []) as $record) {
                if (! is_array($record) || ! is_string($record['id'] ?? null)) {
                    continue;
                }

                $id = $record['id'];

                if (! isset($ai['ids'][$id])) {
                    $inventedIds++;

                    continue;
                }

                $key = $ai['ids'][$id];

                if (isset($seenIds[$id])) {
                    $duplicateKeys[$key] = true;

                    continue;
                }

                $seenIds[$id] = true;
                $aiByKey[$key] = $record;
            }

            $ai['invented_ids'] = $inventedIds;
            $ai['duplicate_ids'] = array_values($duplicateKeys);
            $ai['missing_ids'] = array_values(array_diff(array_keys($ai['ids']), array_keys($seenIds)));
        }

        $assessed = [];

        foreach ($candidates as $candidate) {
            $key = $this->canonicalKeyword((string) ($candidate['keyword'] ?? ''));

            if (isset($deterministic[$key])) {
                $assessed[] = $this->applyClassification($candidate, $deterministic[$key], 'deterministic', true);

                continue;
            }

            // When semantic classification is unavailable, only a search that
            // is exactly the verified category plus a place or "near me" is
            // safe to accept. Everything more specific remains unverified.
            if (($ai['mode'] ?? '') !== 'adaptive') {
                $fallback = $this->deterministicFallbackClassification($candidate, $business, $locality);

                if ($fallback !== null) {
                    $assessed[] = $this->applyClassification($candidate, $fallback, 'deterministic', true);

                    continue;
                }
            }

            if (isset($duplicateKeys[$key])) {
                $assessed[] = $this->unclassified($candidate, 'duplicate_classification_id');

                continue;
            }

            if (isset($aiByKey[$key])) {
                $record = $aiByKey[$key];
                $classification = (string) ($record['classification'] ?? 'unclassified');
                $relevance = (string) ($record['relevance'] ?? 'irrelevant');
                $consistencyError = $this->classificationConsistency($classification, $relevance);

                if ($consistencyError !== null) {
                    $assessed[] = $this->unclassified($candidate, $consistencyError);

                    continue;
                }

                $record['supported_by'] = $this->groundedSupportedBy(
                    (array) ($record['supported_by'] ?? []),
                    $factIds,
                );
                $assessed[] = $this->applyClassification($candidate, $record, 'ai', true);

                continue;
            }

            $reason = isset($classifiedKeys[$key])
                ? (($ai['mode'] ?? '') === 'adaptive' ? 'ai_classification_missing' : 'ai_classification_unavailable')
                : 'classification_set_limit';
            $assessed[] = $this->unclassified($candidate, $reason);
        }

        return ['candidates' => $assessed, 'intelligence' => $ai];
    }

    /**
     * Safe, evidence-only fallback used only when AI classification did not
     * run. The taxonomy must reduce the search to the verified category plus a
     * place or proximity wording; anything that names an offering stays
     * unverified and is not promoted.
     *
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>|null
     */
    private function deterministicFallbackClassification(array $candidate, array $business, string $locality): ?array
    {
        $keyword = trim((string) ($candidate['keyword'] ?? ''));

        if ($keyword === '' || ! $this->taxonomy->mentionsBusiness($keyword, $business)) {
            return null;
        }

        $type = $this->taxonomy->type($keyword, $business, $locality);

        if (! in_array($type, [QueryTaxonomy::CATEGORY, QueryTaxonomy::GEOGRAPHIC, QueryTaxonomy::PROXIMITY], true)) {
            return null;
        }

        $supportedBy = ['category'];

        if (trim((string) ($business['address'] ?? '')) !== '') {
            $supportedBy[] = 'address';
        }

        return [
            'classification' => 'acquisition',
            'relevance' => 'relevant',
            'why_it_matters' => match ($type) {
                QueryTaxonomy::PROXIMITY => 'A customer looking for your kind of business close to where they are right now.',
                QueryTaxonomy::GEOGRAPHIC => 'A customer looking for your kind of business in a particular part of town.',
                default => 'A customer looking for your kind of business.',
            },
            'supported_by' => $supportedBy,
            'requires_confirmation' => false,
            'customer_need' => '',
        ];
    }

    /**
     * Deterministic, safe exclusions that never depend on a hardcoded list of
     * named brands. These are category-agnostic structural signals only. The
     * deterministic layer never promotes a candidate into the acquisition
     * portfolio, so a weak or unavailable AI assessment cannot leak supplier,
     * training, community or competitor terms into the customer report.
     * Training/apprenticeship wording is deliberately left to semantic
     * classification because it is genuinely commercial for schools, trainers
     * and education providers.
     *
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>|null
     */
    private function deterministicExclusion(array $candidate, string $businessName): ?array
    {
        $keyword = mb_strtolower(trim((string) $candidate['keyword']));

        if ($this->isOwnBrand($keyword, $businessName)) {
            return ['classification' => 'own_brand', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($candidate['is_another_language'] === true) {
            return ['classification' => 'unrelated', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if (preg_match('/\b(psi|kpa|mbar|atm|pascal|convert\w*|conversie)\b/iu', $keyword) === 1) {
            return ['classification' => 'unrelated', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($this->looksLikeEmployment($keyword)) {
            return ['classification' => 'employment', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($this->looksLikeCommunity($keyword)) {
            return ['classification' => 'navigational', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($candidate['intent'] === 'navigational' && $this->looksLikeBrandLogin($keyword)) {
            return ['classification' => 'navigational', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $classification
     * @return array<string, mixed>
     */
    private function applyClassification(array $candidate, array $classification, string $provenance, bool $complete, ?string $incompleteReason = null): array
    {
        $candidate['classification'] = (string) ($classification['classification'] ?? 'unclassified');
        $candidate['relevance'] = (string) ($classification['relevance'] ?? 'irrelevant');
        $candidate['why_it_matters'] = (string) ($classification['why_it_matters'] ?? '');
        $candidate['supported_by'] = array_values(array_map('strval', (array) ($classification['supported_by'] ?? [])));
        $candidate['requires_confirmation'] = (bool) ($classification['requires_confirmation'] ?? false);
        $candidate['customer_need'] = mb_strtolower(trim((string) ($classification['customer_need'] ?? '')));
        $candidate['classification_provenance'] = $provenance;
        $candidate['assessment_complete'] = $complete;
        $candidate['incomplete_reason'] = $complete ? null : $incompleteReason;

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function unclassified(array $candidate, string $reason): array
    {
        return $this->applyClassification($candidate, [
            'classification' => 'unclassified',
            'relevance' => 'irrelevant',
            'why_it_matters' => '',
            'supported_by' => [],
            'requires_confirmation' => false,
        ], 'none', false, $reason);
    }

    private function classificationConsistency(string $classification, string $relevance): ?string
    {
        // The classification field is the authoritative bucket for every
        // non-acquisition term. Only "acquisition" is held to a strict
        // relevance bar: a term cannot be claimed as an acquisition keyword
        // unless the model marked it clearly relevant.
        return $classification === 'acquisition' && $relevance !== 'relevant'
            ? 'classification_relevance_mismatch'
            : null;
    }

    /**
     * Every word of the name, as a whole word. Initials count: in "S & D Plumbing" they are what
     * make it a name, and without them every plumbing search would read as a brand search.
     */
    private function isOwnBrand(string $keyword, string $businessName): bool
    {
        $words = fn (string $text): array => preg_split('/[^a-z0-9]+/', str_replace(["'", '’'], '', mb_strtolower(Str::ascii($text))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name = array_diff($words($businessName), ['and', 'the', 'of']);

        return $name !== [] && array_diff($name, $words($keyword)) === [];
    }

    private function looksLikeEmployment(string $keyword): bool
    {
        return preg_match('/\b(job|jobs|career|careers|hiring|vacancy|vacancies|recruit(ing|ment)?|employment|apply now|openings|salary|salaries|wage|wages|pay rate)\b/i', $keyword) === 1;
    }

    private function looksLikeCommunity(string $keyword): bool
    {
        return preg_match('/\b(reddit|quora|forum|forums|stack exchange|subreddit)\b/i', $keyword) === 1;
    }

    private function looksLikeBrandLogin(string $keyword): bool
    {
        return preg_match('/\b(login|log in|sign in|portal|my account|app|download)\b/i', $keyword) === 1;
    }

    /**
     * @param  array<int, string>  $supportedBy
     * @param  array<int, string>  $factIds
     * @return array<int, string>
     */
    private function groundedSupportedBy(array $supportedBy, array $factIds): array
    {
        if ($factIds === []) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('strval', $supportedBy),
            fn (string $id): bool => in_array($id, $factIds, true),
        )));
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function aiClassification(array $candidates, array $business, string $locality, string $country, string $language): array
    {
        if ($candidates === []) {
            return ['mode' => 'adaptive', 'classifications' => [], 'ids' => []];
        }

        $feature = AiBrainFeature::query()->where('key', 'local_search')->first();
        $prompt = $feature?->prompts()
            ->where('key', 'keyword_classification')
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->first();

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return [
                'mode' => 'fallback',
                'reason' => $feature === null || $prompt === null ? 'prompt_unavailable' : 'ai_brain_disabled',
                'classifications' => [],
                'ids' => [],
            ];
        }

        $businessJson = json_encode($this->businessSummary($business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
        $provider = $task->provider;
        $model = $task->model;
        $maxOutputTokens = $task->tokens((int) config('services.prospect_intelligence.keyword_classification_max_output_tokens', 6000));
        $batches = array_chunk(array_values($candidates), self::CLASSIFICATION_BATCH_SIZE);
        $ids = [];
        $classifications = [];
        $inputTokens = 0;
        $outputTokens = 0;
        $estimatedCost = 0.0;
        $cacheHitTokens = 0;
        $cacheMissTokens = 0;
        $reasoningTokens = 0;
        $pricingVersions = [];
        $providers = [];
        $models = [];
        $failedBatches = [];
        $totalCostLimit = (float) config('services.prospect_intelligence.keyword_classification_total_cost_limit_usd', 0.05);
        $costLimitReached = false;
        $offset = 0;

        foreach ($batches as $batch) {
            if ($totalCostLimit > 0 && $estimatedCost >= $totalCostLimit) {
                $costLimitReached = true;
                $failedBatches[] = 'budget_exceeded';

                break;
            }

            $batchIds = [];
            $descriptors = [];

            foreach ($batch as $candidate) {
                $id = 'k'.($offset + 1);
                $offset++;
                $batchIds[$id] = $this->canonicalKeyword((string) $candidate['keyword']);
                $descriptors[] = [
                    'id' => $id,
                    'keyword' => (string) $candidate['keyword'],
                    'intent' => (string) ($candidate['intent'] ?? 'unknown'),
                ];
            }

            $ids += $batchIds;
            $batchParts = $this->prompts->composeParts($prompt, [
                'business' => $businessJson,
                'locality' => trim($locality),
                'country' => $country,
                'language' => $language,
                'candidates' => json_encode($descriptors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            [$result, $failure] = $this->runClassificationBatch($feature, $batchParts, $provider, $model, $maxOutputTokens, $task->effort('low'));

            if ($result === null) {
                $failedBatches[] = $failure;

                continue;
            }

            $classifications = array_merge($classifications, (array) ($result->structured['classifications'] ?? []));
            $inputTokens += (int) ($result->inputTokens ?? 0);
            $outputTokens += (int) ($result->outputTokens ?? 0);
            $estimatedCost += (float) ($result->estimatedCost ?? 0);
            $cacheHitTokens += (int) ($result->promptCacheHitTokens ?? 0);
            $cacheMissTokens += (int) ($result->promptCacheMissTokens ?? 0);
            $reasoningTokens += (int) ($result->reasoningTokens ?? 0);
            $pricingVersions[] = $result->pricingVersion;
            $providers[] = $result->provider;
            $models[] = $result->model;
        }

        if ($classifications === [] && $failedBatches !== []) {
            return [
                'mode' => 'fallback',
                'reason' => $failedBatches[0],
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'classifications' => [],
                'ids' => $ids,
            ];
        }

        return [
            'mode' => 'adaptive',
            'prompt_id' => $prompt->getKey(),
            'prompt_version' => $prompt->version,
            'provider' => $providers[0] ?? $provider,
            'model' => $models[0] ?? (is_string($model) ? $model : null),
            'classifications' => $classifications,
            'ids' => $ids,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'estimated_cost' => $estimatedCost,
            'cache_hit_tokens' => $cacheHitTokens,
            'cache_miss_tokens' => $cacheMissTokens,
            'reasoning_tokens' => $reasoningTokens,
            'pricing_version' => $pricingVersions[0] ?? null,
            'total_cost_limit_usd' => $totalCostLimit,
            'cost_limit_reached' => $costLimitReached,
            'failed_batches' => $failedBatches,
        ];
    }

    /**
     * Run one bounded classification batch with a single retry for transient
     * empty or invalid structured responses. Each attempt is reserved and
     * settled independently so failed billable attempts remain accounted for.
     *
     * @param  array<string, mixed>  $batchParts
     * @return array{0: AiProviderResult|null, 1: string|null}
     */
    private function runClassificationBatch(
        AiBrainFeature $feature,
        array $batchParts,
        string $provider,
        ?string $model,
        int $maxOutputTokens,
        ?string $effort = null,
    ): array {
        $retryable = ['empty_response', 'invalid_response', 'network_error'];

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $reservation = null;

            try {
                $reservation = $this->aiBudgets->reserveOperation(
                    $feature,
                    'search_keyword_classification',
                    $provider,
                    is_string($model) ? $model : null,
                    $maxOutputTokens,
                    projectedInputTokens: 12000,
                    operationCap: (float) config('services.prospect_intelligence.keyword_ai_cost_limit_usd', 0.02),
                );
                $result = $this->router->run(
                    $provider,
                    is_string($model) ? $model : null,
                    ['instructions' => $batchParts['system'], 'prompt' => $batchParts['user']],
                    [
                        'schema' => ProspectIntelligenceSchemas::keywordClassification(),
                        'schema_name' => 'search_keyword_classification',
                        'max_output_tokens' => $maxOutputTokens,
                        'thinking' => 'disabled',
                        'timeout' => 90,
                    ],
                );
                $this->aiBudgets->settleSuccess($reservation, $result);

                return [$result, null];
            } catch (Throwable $exception) {
                if ($reservation !== null) {
                    $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
                }

                $category = $exception instanceof AiBrainException ? $exception->category : 'unknown_error';

                if (! in_array($category, $retryable, true) || $attempt === 2) {
                    return [null, $category];
                }
            }
        }

        return [null, 'unknown_error'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $assessed
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function portfolios(array $assessed): array
    {
        $acquisition = [];
        $informational = [];
        $candidateServices = [];
        $ownBrand = [];
        $competitorBrand = [];
        $rejected = [];

        foreach ($assessed as $candidate) {
            $classification = (string) ($candidate['classification'] ?? 'unclassified');
            $relevance = (string) ($candidate['relevance'] ?? 'irrelevant');
            $complete = ($candidate['assessment_complete'] ?? false) === true;
            $grounded = ($candidate['supported_by'] ?? []) !== [];
            $requiresConfirmation = (bool) ($candidate['requires_confirmation'] ?? false);

            if ($classification === 'acquisition' && $relevance === 'relevant' && $complete && $grounded && ! $requiresConfirmation) {
                $acquisition[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'informational' && $complete) {
                $informational[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'candidate_service' || ($classification === 'acquisition' && $requiresConfirmation)) {
                $candidate = $this->cleanKeyword($candidate);
                $candidate['classification'] = 'candidate_service';
                $candidateServices[] = $candidate;
            } elseif ($classification === 'own_brand') {
                $ownBrand[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'competitor_brand') {
                $competitorBrand[] = $this->cleanKeyword($candidate);
            } else {
                $reason = (string) ($candidate['incomplete_reason'] ?? '');

                if ($reason === '' && $classification === 'acquisition' && ! $grounded) {
                    $reason = 'insufficient_evidence';
                }

                $rejected[] = [
                    'keyword' => (string) ($candidate['keyword'] ?? ''),
                    'classification' => $classification,
                    'relevance' => $relevance,
                    'intent' => (string) ($candidate['intent'] ?? 'unknown'),
                    'reason' => $reason !== '' ? $reason : $classification,
                ];
            }
        }

        return [
            'acquisition_keywords' => $acquisition,
            'informational_topics' => $informational,
            'candidate_services' => $candidateServices,
            'own_brand_keywords' => $ownBrand,
            'competitor_brand_keywords' => $competitorBrand,
            'rejected_candidates' => $rejected,
        ];
    }

    /**
     * Candidate offerings stay hypotheses. A candidate is presented only when
     * it names a plausible offering that is not merely a generic venue-type
     * modifier or a different business model, unless the business evidence
     * already contains that candidate.
     *
     * @param  array<string, mixed>  $portfolios
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function filterCandidateServices(array $portfolios, array $business): array
    {
        $kept = [];
        $rejected = [];

        foreach ((array) ($portfolios['candidate_services'] ?? []) as $candidate) {
            $keyword = trim((string) ($candidate['keyword'] ?? ''));

            $reason = $this->candidateRejectionReason($candidate, $keyword, $business);

            if ($reason !== null) {
                $rejected[] = [
                    'keyword' => $keyword,
                    'classification' => 'candidate_service',
                    'relevance' => 'candidate',
                    'reason' => $reason,
                ];

                continue;
            }

            $kept[] = $candidate;
        }

        $portfolios['candidate_services'] = $kept;
        $portfolios['rejected_candidates'] = [...(array) ($portfolios['rejected_candidates'] ?? []), ...$rejected];

        return $portfolios;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $business
     */
    private function candidateRejectionReason(array $candidate, string $keyword, array $business): ?string
    {
        if ($keyword === '') {
            return 'empty_keyword';
        }

        if (($candidate['intent'] ?? '') === 'informational') {
            return 'informational_topic';
        }

        if ($this->looksLikeEmployment($keyword)) {
            return 'employment';
        }

        return $this->rejectCandidateService($keyword, $business) ? 'generic_keyword_candidate' : null;
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function rejectCandidateService(string $keyword, array $business): bool
    {
        if ($this->matchingOffering($keyword, $this->serviceTerms($business)) !== null) {
            return false;
        }

        if ($this->taxonomy->namesAVenueType($keyword)) {
            return true;
        }

        return preg_match('/\b(mobil|mobile|rental|inchirier|party|petrecere|nunta|wedding|catering|event|eveniment|food truck|camion)\b/u', mb_strtolower(trim(Str::ascii($keyword)))) === 1;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function cleanKeyword(array $candidate): array
    {
        return [
            'keyword' => (string) ($candidate['keyword'] ?? ''),
            'intent' => (string) ($candidate['intent'] ?? 'unknown'),
            'classification' => (string) ($candidate['classification'] ?? ''),
            'relevance' => (string) ($candidate['relevance'] ?? ''),
            'why_it_matters' => (string) ($candidate['why_it_matters'] ?? ''),
            'supported_by' => array_values(array_map('strval', (array) ($candidate['supported_by'] ?? []))),
            'requires_confirmation' => (bool) ($candidate['requires_confirmation'] ?? false),
            'customer_need' => (string) ($candidate['customer_need'] ?? ''),
            'search_volume_national' => $candidate['search_volume_national'] ?? null,
            'search_volume_local' => null,
            'demand_scope' => 'unavailable',
            'classification_provenance' => (string) ($candidate['classification_provenance'] ?? 'none'),
        ];
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<string, int|null>
     */
    private function fetchLocalVolumes(array $keywords, string $locality, string $country, string $language): array
    {
        $keywords = array_values(array_unique(array_filter(
            array_map(fn (string $keyword): string => trim($keyword), $keywords),
            fn (string $keyword): bool => $keyword !== '',
        )));

        if ($keywords === [] || trim($locality) === '') {
            return [];
        }

        try {
            $response = $this->once('search_volume', [$keywords, $locality, $country, $language], fn (): array => $this->client->keywordSearchVolumeLive(
                $keywords,
                $this->cityName($locality),
                $country,
                $language,
            ));
            $volumes = collect((array) data_get($response, 'items', []))
                ->mapWithKeys(fn (array $item): array => [
                    $this->canonicalKeyword((string) ($item['keyword'] ?? '')) => is_numeric(data_get($item, 'search_volume'))
                        ? (int) data_get($item, 'search_volume')
                        : null,
                ])
                ->all();
            $this->recordRequest('keywords_data/google_ads/search_volume', ['keywords' => $keywords, 'city' => $locality, 'country' => $country, 'language' => $language], count($volumes), $response['cost_usd'] ?? null);

            return $volumes;
        } catch (Throwable $exception) {
            $this->recordRequest('keywords_data/google_ads/search_volume', ['city' => $locality, 'error' => mb_substr($exception->getMessage(), 0, 160)], 0, null);

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $portfolios
     * @param  array<string, int|null>  $localVolumes
     * @return array<string, mixed>
     */
    private function withLocalVolumes(array $portfolios, array $localVolumes): array
    {
        foreach (['acquisition_keywords', 'own_brand_keywords', 'candidate_services', 'informational_topics'] as $group) {
            $portfolios[$group] = array_map(function (array $candidate) use ($localVolumes): array {
                $key = $this->canonicalKeyword((string) ($candidate['keyword'] ?? ''));
                $candidate['search_volume_local'] = array_key_exists($key, $localVolumes) ? $localVolumes[$key] : null;
                $candidate['demand_scope'] = $this->demandScope($candidate);

                return $candidate;
            }, (array) ($portfolios[$group] ?? []));
        }

        return $portfolios;
    }

    /**
     * @param  array<string, mixed>  $portfolios
     * @param  array<string, array<string, mixed>>  $stored
     * @return array<string, mixed>
     */
    private function withStoredDemand(array $portfolios, array $stored): array
    {
        foreach (['acquisition_keywords', 'own_brand_keywords', 'candidate_services', 'informational_topics'] as $group) {
            $portfolios[$group] = array_map(function (array $candidate) use ($stored): array {
                $known = $stored[$this->canonicalKeyword((string) ($candidate['keyword'] ?? ''))] ?? [];
                $candidate['search_volume_local'] = $known['search_volume_local'] ?? null;
                $candidate['search_volume_national'] = $known['search_volume_national'] ?? $candidate['search_volume_national'] ?? null;
                $candidate['demand_scope'] = $this->demandScope($candidate);

                return $candidate;
            }, (array) ($portfolios[$group] ?? []));
        }

        return $portfolios;
    }

    /**
     * Overlapping city or state variants describe the same customer need and
     * must not inflate the portfolio or tracking selection. The first accepted
     * candidate keeps its measured demand; every later same-intent variant is
     * recorded as duplicate wording instead of a separate opportunity.
     *
     * @param  array<int, array<string, mixed>>  $acquisition
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function collapseAcquisition(array $acquisition, array $business, string $locality): array
    {
        $seen = [];
        $kept = [];
        $duplicates = [];

        foreach ($acquisition as $candidate) {
            $key = $this->intentKey((string) ($candidate['keyword'] ?? ''), $business, $locality);

            if ($key === '' || ! isset($seen[$key])) {
                $kept[] = $candidate;
                $seen[$key] = true;

                continue;
            }

            $duplicates[] = [
                'keyword' => (string) ($candidate['keyword'] ?? ''),
                'classification' => 'acquisition',
                'relevance' => 'relevant',
                'reason' => 'duplicate_wording',
            ];
        }

        return [$kept, $duplicates];
    }

    /**
     * A stable customer-intent key independent of word order and local
     * administrative wording. Category words, place words and generic
     * qualifiers are removed before folding plurals, so "plumber chicago",
     * "plumber in chicago il" and "chicago area plumber" share one key while
     * "emergency plumber chicago" and "plumber near me" stay distinct.
     *
     * @param  array<string, mixed>  $business
     */
    private function intentKey(string $keyword, array $business, string $locality): string
    {
        if (trim($keyword) === '') {
            return '';
        }

        $scope = $this->taxonomy->scope($keyword, $business, $locality);
        $text = mb_strtolower(trim(Str::ascii($keyword)));
        $text = (string) preg_replace('/[^a-z0-9]+/', ' ', $text);
        $words = array_values(array_filter(preg_split('/\s+/', $text) ?: [], fn (string $word): bool => $word !== ''));
        $remove = collect([
            ...$this->taxonomy->categoryWords($business),
            ...$this->taxonomy->placeWords($business, $locality),
        ])
            ->map(fn (string $word): string => $this->singularToken(mb_strtolower(trim(Str::ascii($word)))))
            ->filter()
            ->all();
        $stop = [
            'in', 'the', 'a', 'an', 'for', 'near', 'me', 'best', 'top', 'local', 'area', 'metro',
            'county', 'state', 'district', 'region', 'city', 'il', 'illinois', 'service', 'services',
            'company', 'companies', 'firm', 'firms', 'provider', 'providers', 'agency', 'agencies',
        ];
        $tokens = [];

        foreach ($words as $word) {
            if (in_array($word, $stop, true)) {
                continue;
            }

            $word = $this->singularToken($word);

            if (mb_strlen($word) < 2 || in_array($word, $stop, true) || in_array($word, $remove, true)) {
                continue;
            }

            $tokens[] = $word;
        }

        sort($tokens);

        return $scope.':'.implode(' ', $tokens);
    }

    /**
     * Reusable service-keyword intelligence for Packages 03B, 03C and 06. Each
     * keyword is linked to a confirmed offering where one is established; other
     * keywords stay labelled as category, informational or candidate rather
     * than being promoted into a service the business may not offer.
     *
     * @param  array<string, mixed>  $portfolios
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function serviceKeywordIntelligence(array $portfolios, array $business): array
    {
        $services = $this->serviceTerms($business);
        $byService = [];
        $byKeyword = [];

        foreach (['acquisition_keywords', 'informational_topics', 'candidate_services'] as $group) {
            foreach ((array) ($portfolios[$group] ?? []) as $row) {
                $keyword = trim((string) ($row['keyword'] ?? ''));

                if ($keyword === '') {
                    continue;
                }

                $relation = match ($group) {
                    'informational_topics' => 'informational',
                    'candidate_services' => 'candidate_offering',
                    default => 'category',
                };
                $offering = $this->matchingOffering($keyword, $services);

                if ($offering !== null) {
                    $relation = $group === 'candidate_services' ? 'candidate_offering' : 'confirmed_offering';
                } elseif ($group === 'candidate_services') {
                    $offering = $this->candidateOfferingName($keyword, $business, $services);
                }

                $serviceKey = $offering === null ? null : $this->factSlug($offering);
                $entry = [
                    'keyword' => $keyword,
                    'classification' => (string) ($row['classification'] ?? $group),
                    'relation' => $relation,
                    'offering' => $offering,
                    'service_key' => $serviceKey,
                ];
                $byKeyword[$keyword] = $entry;

                if ($serviceKey !== null) {
                    $byService[$serviceKey] ??= ['offering' => $offering, 'keywords' => []];
                    $byService[$serviceKey]['keywords'][] = $keyword;
                }
            }
        }

        return [
            'by_service' => array_values($byService),
            'by_keyword' => $byKeyword,
        ];
    }

    /**
     * @param  array<int, string>  $services
     */
    private function matchingOffering(string $keyword, array $services): ?string
    {
        $keywordTokens = $this->matchTokens($keyword);

        if ($keywordTokens === []) {
            return null;
        }

        $matches = [];

        foreach ($services as $service) {
            $serviceText = trim((string) $service);
            $serviceTokens = $this->matchTokens($serviceText);

            if ($serviceTokens === [] || mb_strlen($serviceText) < 4) {
                continue;
            }

            $keywordCoversService = array_diff($serviceTokens, $keywordTokens) === [];
            $serviceCoversKeyword = array_diff($keywordTokens, $serviceTokens) === [];

            if (! $keywordCoversService && ! $serviceCoversKeyword) {
                continue;
            }

            if (! $this->taxonomy->actionsCompatible($serviceText, $keyword)) {
                continue;
            }

            // Prefer the most specific service: one that explains more of the
            // keyword, then the one with the most overlapping tokens.
            $overlap = count(array_intersect($serviceTokens, $keywordTokens));
            $matches[] = [
                'service' => $serviceText,
                'overlap' => $overlap,
                'service_token_count' => count($serviceTokens),
                'keyword_token_count' => count($keywordTokens),
            ];
        }

        if ($matches === []) {
            return null;
        }

        usort($matches, function (array $a, array $b): int {
            return [$b['overlap'], $b['service_token_count'], $b['keyword_token_count']]
                <=> [$a['overlap'], $a['service_token_count'], $a['keyword_token_count']];
        });

        return $matches[0]['service'];
    }

    /**
     * Normalized content tokens shared by keyword-to-service matching and the
     * growth opportunity engine. Numbers, stop words and short fragments are
     * excluded so "repair" and "installation" remain the meaningful terms.
     *
     * @return array<int, string>
     */
    private function matchTokens(string $phrase): array
    {
        $normalized = mb_strtolower(trim(Str::ascii($phrase)));
        $normalized = (string) preg_replace('/[^a-z0-9\s]/u', ' ', $normalized);
        $stop = [
            'the', 'a', 'an', 'and', 'for', 'of', 'with', 'in', 'on', 'at', 'near', 'by',
            'best', 'top', 'local', 'service', 'services', 'company', 'companies', 'repair',
        ];

        return array_values(array_filter(array_map(
            fn (string $token): string => trim($token),
            preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [],
        ), fn (string $token): bool => mb_strlen($token) >= 2 && ! in_array($token, $stop, true)));
    }

    /**
     * A candidate-service name is the residual customer need after removing
     * category and place words. It stays an unverified candidate.
     *
     * @param  array<string, mixed>  $business
     * @param  array<int, string>  $services
     */
    private function candidateOfferingName(string $keyword, array $business, array $services): ?string
    {
        $words = preg_split('/\s+/', (string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(trim(Str::ascii($keyword))))) ?: [];
        $remove = collect([...$this->taxonomy->categoryWords($business), ...$this->taxonomy->placeWords($business)])
            ->map(fn (string $word): string => mb_strtolower(trim(Str::ascii($word))))
            ->filter()
            ->all();
        $tokens = array_values(array_filter($words, fn (string $word): bool => ! in_array($word, $remove, true) && mb_strlen($word) >= 3));

        if ($tokens === []) {
            return null;
        }

        $candidate = trim(implode(' ', $tokens));

        return $this->matchingOffering($candidate, $services) ?? $candidate;
    }

    /**
     * @param  array<int, array<string, mixed>>  $accepted
     * @return array<int, array<string, mixed>>
     */
    private function prioritize(array $accepted, array $business, string $locality): array
    {
        $limit = max(3, (int) config('services.prospect_intelligence.keyword_portfolio_limit', 16));

        return collect($accepted)
            ->sortByDesc(fn (array $candidate): int => $this->priorityScore($candidate, $business, $locality))
            ->take($limit)
            ->values()
            ->map(function (array $candidate, int $index): array {
                $candidate['priority'] = $index + 1;

                return $candidate;
            })
            ->all();
    }

    private function priorityScore(array $candidate, array $business, string $locality): int
    {
        $grounded = ($candidate['supported_by'] ?? []) !== [] ? 100_000_000 : 0;
        $local = is_numeric($candidate['search_volume_local'] ?? null) ? 1_000_000_000 + min((int) $candidate['search_volume_local'], 999_999) : 0;
        $national = is_numeric($candidate['search_volume_national'] ?? null) ? min((int) $candidate['search_volume_national'], 999_999) : 0;
        $geographicWording = $this->taxonomy->scope((string) ($candidate['keyword'] ?? ''), $business, $locality) !== QueryTaxonomy::CATEGORY ? 10_000_000 : 0;
        $specificOffering = $this->taxonomy->type((string) ($candidate['keyword'] ?? ''), $business, $locality) === QueryTaxonomy::OFFERING ? 1_000_000 : 0;

        return $grounded + $local + $geographicWording + $specificOffering + $national;
    }

    private function demandScope(array $candidate): string
    {
        if (is_numeric($candidate['search_volume_local'] ?? null)) {
            return 'local';
        }

        if (is_numeric($candidate['search_volume_national'] ?? null)) {
            return 'national';
        }

        return 'unavailable';
    }

    /**
     * Choose the most valuable, semantically distinct acquisition terms for
     * future geographic tracking instead of blindly taking the first three.
     *
     * @param  array<int, array<string, mixed>>  $acquisition
     * @return array<int, array<string, mixed>>
     */
    private function selectGeoTracking(array $acquisition, array $business = [], string $locality = ''): array
    {
        if ($acquisition === []) {
            return [];
        }

        $verifiedTerms = $this->serviceTerms($business);
        $selected = [];
        $seen = [];

        $eligible = collect($acquisition)
            ->filter(function (array $candidate) use ($verifiedTerms): bool {
                if (! $this->geoEligible((string) ($candidate['keyword'] ?? ''))) {
                    return false;
                }

                if (($candidate['query_type'] ?? null) !== QueryTaxonomy::OFFERING) {
                    return true;
                }

                if ($this->matchingOffering((string) ($candidate['keyword'] ?? ''), $verifiedTerms) !== null) {
                    return true;
                }

                return ! $this->looksLikeEnglishVenueCharacteristic((string) ($candidate['keyword'] ?? ''));
            })
            ->sortByDesc(fn (array $candidate): int => $this->geoPriorityScore($candidate, $business, $locality, $verifiedTerms))
            ->values();

        foreach ($eligible as $candidate) {
            $offering = $this->offeringKey((string) ($candidate['keyword'] ?? ''));
            $need = (string) ($candidate['customer_need'] ?? '');
            // A neighbourhood search is a different opportunity from a city-wide one.
            $area = $this->taxonomy->scope((string) ($candidate['keyword'] ?? ''), $business, $locality) === 'neighbourhood' ? ':neighbourhood' : '';
            $needKey = $need !== '' ? 'need:'.$need.$area : null;

            if ($offering === '' || isset($seen[$offering]) || ($needKey !== null && isset($seen[$needKey]))) {
                continue;
            }

            $seen[$offering] = true;

            if ($needKey !== null) {
                $seen[$needKey] = true;
            }

            $selected[] = $candidate;

            if (count($selected) >= self::GEO_TRACKING_LIMIT) {
                break;
            }
        }

        return $selected;
    }

    /**
     * List-intent and pricing-information searches are poor geographic
     * competitor observations even when they contain the category. They are
     * kept in the wider portfolio but excluded from tracking selection.
     */
    private function geoEligible(string $keyword): bool
    {
        $keyword = mb_strtolower(trim(Str::ascii($keyword)));

        if (preg_match('/\b(top\s+\d+|biggest|largest|most popular|best\s+...lists?)\b/u', $keyword) === 1) {
            return false;
        }

        if (preg_match('/\b(resort|amenity|parking|cleaning|service|processing|booking|reservation)\s+fee\b/u', $keyword) === 1) {
            return false;
        }

        return true;
    }

    /**
     * An unverified characteristic such as "new", "to work" or "open late"
     * must not become a geographic tracking priority. English-only so other
     * languages are not accidentally filtered by English filler words.
     */
    private function looksLikeEnglishVenueCharacteristic(string $keyword): bool
    {
        return preg_match('/\b(new|to work|work friendly|open late|late night|rooftop|patio|cat cafe|dog friendly|happy hour|live music|romantic|kid friendly|near union station)\b/iu', $keyword) === 1;
    }

    /**
     * Geographic tracking is selected for the strongest local customer
     * discovery terms, not for low-volume venue characteristics that the
     * business has not confirmed.
     *
     * @param  array<int, string>  $verifiedTerms
     */
    private function geoPriorityScore(array $candidate, array $business, string $locality, array $verifiedTerms): int
    {
        $local = is_numeric($candidate['search_volume_local'] ?? null)
            ? min((int) $candidate['search_volume_local'], 999999)
            : 0;
        $national = is_numeric($candidate['search_volume_national'] ?? null)
            ? min((int) $candidate['search_volume_national'], 999999)
            : 0;
        $scope = $this->taxonomy->scope((string) ($candidate['keyword'] ?? ''), $business, $locality);
        $scopeBonus = in_array($scope, [QueryTaxonomy::PROXIMITY, QueryTaxonomy::GEOGRAPHIC, 'neighbourhood'], true)
            ? 1_000_000
            : 0;
        $verifiedBonus = $this->matchingOffering((string) ($candidate['keyword'] ?? ''), $verifiedTerms) !== null
            ? 10_000_000
            : 0;
        $supportedBonus = ($candidate['supported_by'] ?? []) !== [] ? 100_000_000 : 0;
        $categoryBonus = $this->mentionsCategory((string) ($candidate['keyword'] ?? ''), $business) ? 50_000_000 : 0;
        $unverifiedOfferingPenalty = $this->taxonomy->type((string) ($candidate['keyword'] ?? ''), $business, $locality) === QueryTaxonomy::OFFERING
            && $this->matchingOffering((string) ($candidate['keyword'] ?? ''), $verifiedTerms) === null
            ? -25_000_000
            : 0;

        return $supportedBonus + $categoryBonus + $verifiedBonus + $unverifiedOfferingPenalty + ($local * 1000) + $scopeBonus + $national;
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function mentionsCategory(string $keyword, array $business): bool
    {
        $words = preg_split('/\s+/', mb_strtolower(trim(Str::ascii($keyword))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $categoryWords = collect($this->taxonomy->categoryWords($business))
            ->map(fn (string $word): string => mb_strtolower(trim(Str::ascii($word))))
            ->filter(fn (string $word): bool => mb_strlen($word) >= 3)
            ->all();

        return array_intersect($words, $categoryWords) !== [];
    }

    /**
     * Light English/Romanian plural folding so "bar" and "baruri" or
     * "dentist" and "dentists" count as the same offering.
     */
    private function singularToken(string $token): string
    {
        if (mb_strlen($token) >= 6 && str_ends_with($token, 'uri')) {
            return mb_substr($token, 0, -3);
        }

        if (mb_strlen($token) >= 5 && str_ends_with($token, 'ies')) {
            return mb_substr($token, 0, -3).'y';
        }

        if (mb_strlen($token) >= 5 && str_ends_with($token, 's') && ! str_ends_with($token, 'ss')) {
            return mb_substr($token, 0, -1);
        }

        return $token;
    }

    private function offeringKey(string $keyword): string
    {
        $normalized = mb_strtolower(trim(Str::ascii($keyword)));
        $normalized = (string) preg_replace('/\b(best|top|near me|near|local|the|in|and|for|a|an|of|with|service|services|company|companies|agency|agencies|firm|firms|provider|providers|serviciu|servicii|companie|companii|agentie|agentii|firma|firme|cel mai bun|cea mai buna|aproape de mine|online|digital|digitala|internet)\b/', ' ', $normalized);
        $tokens = preg_split('/\s+/', $normalized) ?: [];
        $tokens = array_values(array_filter(array_map(fn (string $token): string => $this->singularToken(trim($token)), $tokens), fn (string $token): bool => mb_strlen($token) >= 2));
        sort($tokens);

        return implode(' ', $tokens);
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function seeds(array $business, string $locality = '', array $aiGeneratedQueries = [], string $language = 'en'): array
    {
        $businessName = (string) ($business['business_name'] ?? '');
        // A bare category such as "Bar" is ambiguous (pressure unit, nightlife in
        // other cities). Seed with the natural local-language customer searches
        // the business-understanding step produced, then the category in its
        // local context, then the verified category and service terms.
        $localSeeds = collect($aiGeneratedQueries)
            ->map(fn ($item): string => is_array($item) ? (string) ($item['query'] ?? $item['keyword'] ?? '') : (string) $item)
            // Brand searches are not discovery seeds.
            ->filter(fn (string $term): bool => trim($term) !== '' && ! $this->isOwnBrand(mb_strtolower($term), $businessName))
            ->take(6)
            ->all();
        $category = $this->categoryKey($business);
        $categoryInCity = ($category !== null && trim($locality) !== '' && ! str_contains(mb_strtolower($category), mb_strtolower($locality)))
            ? $category.' '.trim($locality)
            : null;

        return collect([
            ...$localSeeds,
            $categoryInCity,
            // Outside English a bare category word pulls in unrelated meanings.
            $language !== 'en' && $categoryInCity !== null ? null : $category,
            ...$this->additionalCategoryTerms($business),
            ...$this->serviceTerms($business),
        ])
            ->map(fn ($term): string => trim((string) $term))
            ->filter(fn (string $term): bool => $term !== '')
            ->unique(fn (string $term): string => mb_strtolower($term))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function categoryKey(array $business): ?string
    {
        $category = trim((string) (
            $business['category']
            ?? $business['primary_category']['displayName']
            ?? $business['primary_category']['name']
            ?? ''
        ));

        return $category === '' ? null : $category;
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function additionalCategoryTerms(array $business): array
    {
        return collect((array) ($business['additional_categories'] ?? []))
            ->map(fn ($item): string => is_array($item)
                ? trim((string) ($item['name'] ?? $item['displayName'] ?? ''))
                : trim((string) $item))
            ->filter(fn (string $term): bool => $term !== '')
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function serviceTerms(array $business): array
    {
        $items = collect((array) ($business['services'] ?? $business['service_items'] ?? []))
            ->map(fn ($item): string => is_array($item)
                ? trim((string) ($item['name'] ?? $item['title'] ?? $item['displayName'] ?? ''))
                : trim((string) $item))
            ->filter(fn (string $term): bool => $term !== '');

        $inventory = (array) ($business['service_inventory'] ?? []);

        foreach ((array) ($inventory['confirmed_offerings'] ?? []) as $service) {
            $this->pushServiceName($items, $service);
        }

        // Older raw service inventories carry their own status. Candidate and
        // market-opportunity rows are discovery hypotheses, not verified facts,
        // so they must never be seeded as though the business offers them.
        foreach ((array) ($inventory['services'] ?? []) as $service) {
            if (! is_array($service) || in_array($service['status'] ?? null, [
                'possible_confirmation',
                'market_opportunity',
                'needs_improvement',
            ], true)) {
                continue;
            }

            $this->pushServiceName($items, $service);
        }

        return $items
            ->map(fn (string $term): string => trim($term))
            ->filter(fn (string $term): bool => $term !== '')
            ->unique(fn (string $term): string => mb_strtolower($term))
            ->take(20)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, string>  $items
     * @param  array<string, mixed>|string  $service
     */
    private function pushServiceName($items, mixed $service): void
    {
        $name = is_array($service)
            ? trim((string) ($service['name'] ?? $service['title'] ?? $service['displayName'] ?? $service['id'] ?? ''))
            : trim((string) $service);

        if ($name !== '') {
            $items->push($name);
        }
    }

    private function canonicalKeyword(string $keyword): string
    {
        return mb_strtolower(trim(Str::ascii($keyword)));
    }

    /**
     * Stable fact identifiers the classifier may reference. These are derived
     * deterministically from the verified business context and never from an
     * AI-generated explanation, so an unsupported "supported_by" value cannot
     * be mistaken for verified business evidence.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function validFactIds(array $business): array
    {
        return array_keys($this->availableFacts($business));
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, string>
     */
    private function availableFacts(array $business): array
    {
        $facts = [];
        $businessName = trim((string) ($business['business_name'] ?? ''));
        $category = $this->categoryKey($business);
        $description = trim((string) ($business['description'] ?? ''));
        $website = $business['website'] ?? $business['url'] ?? null;
        $address = trim((string) ($business['address'] ?? ''));
        $serviceArea = $business['service_area'] ?? null;
        $businessModel = $business['business_model'] ?? null;

        if ($businessName !== '') {
            $facts['business_name'] = $businessName;
        }

        if ($category !== null && $category !== '') {
            $facts['category'] = $category;
        }

        foreach ($this->additionalCategoryTerms($business) as $term) {
            $facts['additional_category:'.$this->factSlug($term)] = $term;
        }

        foreach ($this->serviceTerms($business) as $term) {
            $facts['service:'.$this->factSlug($term)] = $term;
        }

        if ($description !== '') {
            $facts['description'] = 'Business description';
        }

        if (filled($website)) {
            $facts['website'] = 'Business website';
        }

        if ($address !== '') {
            $facts['address'] = 'Business address';
        }

        if (filled($serviceArea)) {
            $facts['service_area'] = 'Service area';
        }

        if (filled($businessModel)) {
            $facts['business_model'] = 'Business model';
        }

        return $facts;
    }

    private function factSlug(string $value): string
    {
        $slug = Str::slug(Str::ascii($value), '-');

        return $slug === '' ? 'unnamed' : $slug;
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function businessSummary(array $business): array
    {
        $description = trim((string) ($business['description'] ?? ''));

        return [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'category' => $this->categoryKey($business),
            'additional_categories' => $this->additionalCategoryTerms($business),
            'services' => $this->serviceTerms($business),
            'description' => $description !== '' ? mb_substr($description, 0, 500) : null,
            'website' => $business['website'] ?? $business['url'] ?? null,
            'address' => (string) ($business['address'] ?? ''),
            'service_area' => $business['service_area'] ?? null,
            'business_model' => $business['business_model'] ?? null,
            'available_facts' => $this->availableFacts($business),
        ];
    }

    /**
     * @param  array<string, mixed>  $intelligence
     */
    private function portfolioStatus(array $intelligence, array $acquisition, bool $providerFailed, bool $hasIncomplete): string
    {
        if (($intelligence['mode'] ?? '') === 'fallback') {
            return $acquisition === [] ? 'temporarily_unavailable' : 'partially_assessed';
        }

        if ($providerFailed && $acquisition === []) {
            return 'provider_failure';
        }

        if ($acquisition === []) {
            return 'insufficient_evidence';
        }

        return ($providerFailed || $hasIncomplete) ? 'partially_assessed' : 'available';
    }

    /**
     * @param  array<string, mixed>  $intelligence
     * @return array<int, string>
     */
    private function limitations(string $businessName, string $locality, array $intelligence, bool $providerFailed): array
    {
        $limitations = [
            'Demand is an estimate from Google keyword datasets, not actual Google Business Profile impressions, clicks or guaranteed customers.',
            'Country-level estimates come from the DataForSEO Labs keyword dataset; city-level estimates come from Google Ads keyword data where available.',
        ];

        if (($intelligence['mode'] ?? '') === 'fallback') {
            $limitations[] = 'Semantic classification was unavailable, so only conservatively validated searches are shown.';
        }

        if ($providerFailed) {
            $limitations[] = 'Some keyword suggestions could not be refreshed because the search provider was temporarily unavailable.';
        }

        if ($businessName === '' || $locality === '') {
            $limitations[] = 'Business identity or locality was incomplete, so brand and geographic filtering is limited.';
        }

        return $limitations;
    }

    /**
     * Application cache key for a validated keyword portfolio. It includes
     * every dimension that changes the result, so a cached portfolio can
     * never leak across businesses or be served for a stale model, prompt,
     * knowledge or schema version.
     *
     * @param  array<string, mixed>  $business
     * @param  array<int, string|array<string, mixed>>  $aiGeneratedQueries
     */
    private function portfolioCacheKey(
        array $business,
        string $locality,
        string $country,
        string $language,
        array $aiGeneratedQueries,
    ): ?string {
        if (! (bool) config('services.prospect_intelligence.keyword_cache_enabled', true)) {
            return null;
        }

        return 'prospect:keyword-portfolio:'.hash('sha256', json_encode([
            'version' => 10,
            'rules' => self::RULES_VERSION,
            // Sampled activity changes between retrievals and never shapes research.
            'business' => array_diff_key($business, ['reviews_activity' => 1, 'post_activity' => 1]),
            'locality' => $locality,
            'country' => $country,
            'language' => $language,
            'generated' => $aiGeneratedQueries,
            'provider' => app(AiTaskResolver::class)->route('keyword_classification')->provider,
            'model' => (string) app(AiTaskResolver::class)->route('keyword_classification')->model,
            'prompt_version' => $this->classificationPromptVersion(),
            'knowledge_version' => $this->localSearchKnowledgeVersion(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function classificationPromptVersion(): ?int
    {
        $feature = AiBrainFeature::query()->where('key', 'local_search')->first();

        return $feature?->prompts()
            ->where('key', 'keyword_classification')
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->value('version');
    }

    private function localSearchKnowledgeVersion(): ?int
    {
        return AiBrainFeature::query()->where('key', 'local_search')->first()?->activeKnowledgeVersion()?->version;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPortfolio(string $reason, string $status = 'unavailable'): array
    {
        return [
            'scope' => 'Relevant commercial keyword candidates with separately measured country and city demand.',
            'status' => $status,
            'keywords' => [],
            'acquisition_keywords' => [],
            'informational_topics' => [],
            'candidate_services' => [],
            'own_brand_keywords' => [],
            'competitor_brand_keywords' => [],
            'rejected_candidates' => [],
            'geo_tracking_candidates' => [],
            'intelligence' => ['mode' => 'fallback', 'reason' => $reason],
            'limitations' => [$reason],
        ];
    }
}
