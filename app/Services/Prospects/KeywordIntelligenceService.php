<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Str;
use Throwable;

/**
 * Business-specific commercial keyword intelligence.
 *
 * The portfolio is built from two sources: AI-generated customer-search
 * candidates (hypotheses that are always validated before use) and DataForSEO
 * Labs keyword candidates (provider suggestions, never approved keywords).
 * Every candidate receives a semantic classification with a stable identifier,
 * the portfolios are split by purpose, and demand is measured separately for
 * country and city scope. Nothing is accepted into the acquisition portfolio
 * unless a classification with complete semantic assessment supports it.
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

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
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
        $businessName = trim((string) ($business['business_name'] ?? ''));

        $candidates = $this->mergeCandidates(
            $this->providerCandidates($business, $country, $language),
            $this->normalizeGeneratedQueries($aiGeneratedQueries),
        );

        if ($candidates === []) {
            return $this->emptyPortfolio('No keyword candidates were available for this business.');
        }

        $assessed = $this->classify($candidates, $business, $locality, $country, $language);
        $portfolios = $this->portfolios($assessed['candidates']);
        $acquisition = $this->prioritize(
            $this->attachLocalDemand($portfolios['acquisition_keywords'], $locality, $country, $language),
        );

        return [
            'scope' => 'Relevant commercial keyword candidates with separately measured country and city demand.',
            'status' => 'available',
            'country' => $country,
            'language' => $language,
            'keywords' => $acquisition,
            'acquisition_keywords' => $acquisition,
            'informational_topics' => $portfolios['informational_topics'],
            'candidate_services' => $portfolios['candidate_services'],
            'own_brand_keywords' => $portfolios['own_brand_keywords'],
            'competitor_brand_keywords' => $portfolios['competitor_brand_keywords'],
            'rejected_candidates' => $portfolios['rejected_candidates'],
            'geo_tracking_candidates' => array_slice($acquisition, 0, self::GEO_TRACKING_LIMIT),
            'intelligence' => $assessed['intelligence'],
            'limitations' => $this->limitations($businessName, $locality, $assessed['intelligence']),
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, array<string, mixed>>
     */
    private function providerCandidates(array $business, string $country, string $language): array
    {
        $seeds = $this->seeds($business);

        if ($seeds === []) {
            return [];
        }

        try {
            $ideas = $this->client->keywordIdeasLive(
                array_slice($seeds, 0, 10),
                $country,
                $language,
                40,
                null,
                ['relevance,desc', 'keyword_info.search_volume,desc'],
            );
        } catch (Throwable $exception) {
            return [['provider_failure' => mb_substr($exception->getMessage(), 0, 180)]];
        }

        return $this->normalizeProviderItems($this->flattenProviderItems($ideas['items'] ?? []));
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
                    return ['keyword' => trim($item), 'intent' => 'unknown', 'supported_by' => []];
                }

                return [
                    'keyword' => trim((string) ($item['query'] ?? $item['keyword'] ?? '')),
                    'intent' => (string) ($item['intent'] ?? 'unknown'),
                    'supported_by' => array_values(array_map('strval', (array) ($item['supported_by'] ?? []))),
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
        $seen = [];

        foreach ([...$generated, ...$provider] as $candidate) {
            $key = $this->canonicalKeyword((string) ($candidate['keyword'] ?? ''));

            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $merged[] = $candidate;
        }

        return $merged;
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
        $deterministic = [];
        $semantic = [];

        foreach ($candidates as $candidate) {
            $key = $this->canonicalKeyword((string) ($candidate['keyword']));
            $excluded = $this->deterministicExclusion($candidate, $businessName);

            if ($excluded !== null) {
                $deterministic[$key] = $excluded;
            } else {
                $semantic[$key] = $candidate;
            }
        }

        $ordered = collect($semantic)
            ->sortByDesc(fn (array $candidate): array => [
                $candidate['provenance'] === 'ai_generated' ? 1 : 0,
                (int) ($candidate['search_volume_national'] ?? 0),
            ])
            ->values()
            ->all();
        $classifiedSet = array_slice($ordered, 0, self::CLASSIFICATION_SET_LIMIT);
        $classifiedKeys = collect($classifiedSet)->mapWithKeys(fn (array $candidate): array => [
            $this->canonicalKeyword((string) $candidate['keyword']) => true,
        ])->all();

        $ai = $this->aiClassification($classifiedSet, $business, $locality, $country, $language);
        $aiByKey = [];
        $inventedIds = 0;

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
                $aiByKey[$key] = $record;
            }

            $ai['invented_ids'] = $inventedIds;
            $ai['missing_ids'] = array_values(array_diff(array_values($ai['ids']), array_keys($aiByKey)));
        }

        $assessed = [];

        foreach ($candidates as $candidate) {
            $key = $this->canonicalKeyword((string) ($candidate['keyword']));

            if (isset($deterministic[$key])) {
                $assessed[] = $this->applyClassification($candidate, $deterministic[$key], 'deterministic', true);

                continue;
            }

            if (isset($aiByKey[$key])) {
                $assessed[] = $this->applyClassification($candidate, $aiByKey[$key], 'ai', true);

                continue;
            }

            $assessed[] = $this->applyClassification($candidate, [
                'classification' => 'unclassified',
                'relevance' => 'irrelevant',
                'why_it_matters' => '',
                'supported_by' => [],
                'requires_confirmation' => false,
            ], 'none', false, isset($classifiedKeys[$key]) ? 'ai_classification_missing' : 'classification_set_limit');
        }

        return ['candidates' => $assessed, 'intelligence' => $ai];
    }

    /**
     * Deterministic, safe exclusions that never depend on a hardcoded list of
     * named brands. These are category-agnostic structural signals only. The
     * deterministic layer never promotes a candidate into the acquisition
     * portfolio, so a weak or unavailable AI assessment cannot leak supplier,
     * training, community or competitor terms into the customer report.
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

        if ($this->looksLikeEmployment($keyword)) {
            return ['classification' => 'employment', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($this->looksLikeTraining($keyword)) {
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
        return $candidate + [
            'classification' => (string) ($classification['classification'] ?? 'unclassified'),
            'relevance' => (string) ($classification['relevance'] ?? 'irrelevant'),
            'why_it_matters' => (string) ($classification['why_it_matters'] ?? ''),
            'supported_by' => array_values(array_map('strval', (array) ($classification['supported_by'] ?? []))),
            'requires_confirmation' => (bool) ($classification['requires_confirmation'] ?? false),
            'classification_provenance' => $provenance,
            'assessment_complete' => $complete,
            'incomplete_reason' => $complete ? null : $incompleteReason,
        ];
    }

    private function isOwnBrand(string $keyword, string $businessName): bool
    {
        if ($businessName === '') {
            return false;
        }

        $tokens = preg_split('/\s+/', mb_strtolower(Str::ascii($businessName)) ?: '');
        $tokens = array_values(array_filter((array) $tokens, fn (string $token): bool => mb_strlen($token) >= 3));
        $normalizedKeyword = mb_strtolower(Str::ascii($keyword));

        return $tokens !== []
            && collect($tokens)->every(fn (string $token): bool => str_contains($normalizedKeyword, $token));
    }

    private function looksLikeEmployment(string $keyword): bool
    {
        return preg_match('/\b(job|jobs|career|careers|hiring|vacancy|vacancies|recruit(ing|ment)?|employment|apply now|openings)\b/i', $keyword) === 1;
    }

    private function looksLikeTraining(string $keyword): bool
    {
        return preg_match('/\b(apprenticeship|apprentice|internship|training|trainee|certification|school|course|classes|degree|license exam)\b/i', $keyword) === 1;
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

        $ids = [];
        $descriptors = [];

        foreach (array_values($candidates) as $index => $candidate) {
            $id = 'k'.($index + 1);
            $ids[$id] = $this->canonicalKeyword((string) $candidate['keyword']);
            $descriptors[] = [
                'id' => $id,
                'keyword' => (string) $candidate['keyword'],
                'intent' => (string) ($candidate['intent'] ?? 'unknown'),
            ];
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business' => json_encode($this->businessSummary($business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'locality' => trim($locality),
            'country' => $country,
            'language' => $language,
            'candidates' => json_encode($descriptors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $maxOutputTokens = (int) config('services.prospect_intelligence.keyword_classification_max_output_tokens', 6000);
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
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => ProspectIntelligenceSchemas::keywordClassification(),
                    'schema_name' => 'search_keyword_classification',
                    'max_output_tokens' => $maxOutputTokens,
                    'reasoning_effort' => 'low',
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
                'rationale' => (string) ($result->structured['rationale'] ?? ''),
                'classifications' => (array) ($result->structured['classifications'] ?? []),
                'ids' => $ids,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
            ];
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            return [
                'mode' => 'fallback',
                'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'classifications' => [],
                'ids' => [],
            ];
        }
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

            if ($classification === 'acquisition' && $relevance === 'relevant' && ($candidate['assessment_complete'] ?? false) === true) {
                $acquisition[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'informational' && $relevance === 'relevant') {
                $informational[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'candidate_service') {
                $candidateServices[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'own_brand') {
                $ownBrand[] = $this->cleanKeyword($candidate);
            } elseif ($classification === 'competitor_brand') {
                $competitorBrand[] = $this->cleanKeyword($candidate);
            } else {
                $rejected[] = [
                    'keyword' => (string) ($candidate['keyword'] ?? ''),
                    'classification' => $classification,
                    'relevance' => $relevance,
                    'intent' => (string) ($candidate['intent'] ?? 'unknown'),
                    'reason' => (string) ($candidate['incomplete_reason'] ?? $classification),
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
            'search_volume_national' => $candidate['search_volume_national'] ?? null,
            'search_volume_local' => null,
            'demand_scope' => 'unavailable',
            'classification_provenance' => (string) ($candidate['classification_provenance'] ?? 'none'),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $accepted
     * @return array<int, array<string, mixed>>
     */
    private function attachLocalDemand(array $accepted, string $locality, string $country, string $language): array
    {
        if ($accepted === [] || trim($locality) === '') {
            return $accepted;
        }

        try {
            $response = $this->client->keywordSearchVolumeLive(
                collect($accepted)->pluck('keyword')->all(),
                $locality,
                $country,
                $language,
            );
            $localVolumes = collect((array) data_get($response, 'items', []))
                ->mapWithKeys(fn (array $item): array => [
                    $this->canonicalKeyword((string) ($item['keyword'] ?? '')) => is_numeric(data_get($item, 'search_volume'))
                        ? (int) data_get($item, 'search_volume')
                        : null,
                ])
                ->all();
        } catch (Throwable) {
            $localVolumes = [];
        }

        return collect($accepted)
            ->map(function (array $candidate) use ($localVolumes): array {
                $key = $this->canonicalKeyword((string) $candidate['keyword']);
                $candidate['search_volume_local'] = $localVolumes[$key] ?? null;
                $candidate['demand_scope'] = $this->demandScope($candidate);

                return $candidate;
            })
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $accepted
     * @return array<int, array<string, mixed>>
     */
    private function prioritize(array $accepted): array
    {
        $limit = max(3, (int) config('services.prospect_intelligence.keyword_portfolio_limit', 16));

        return collect($accepted)
            ->sortByDesc(fn (array $candidate): int => $this->priorityScore($candidate))
            ->take($limit)
            ->values()
            ->map(function (array $candidate, int $index): array {
                $candidate['priority'] = $index + 1;

                return $candidate;
            })
            ->all();
    }

    private function priorityScore(array $candidate): int
    {
        $grounded = ($candidate['supported_by'] ?? []) !== [] ? 100_000_000 : 0;
        $local = is_numeric($candidate['search_volume_local'] ?? null) ? 1_000_000 + min((int) $candidate['search_volume_local'], 999_999) : 0;
        $national = is_numeric($candidate['search_volume_national'] ?? null) ? min((int) $candidate['search_volume_national'], 999_999) : 0;

        return $grounded + $local + $national;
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
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function seeds(array $business): array
    {
        return collect([
            $this->categoryKey($business),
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
        return collect((array) ($business['services'] ?? $business['service_items'] ?? []))
            ->map(fn ($item): string => is_array($item)
                ? trim((string) ($item['name'] ?? $item['title'] ?? $item['displayName'] ?? ''))
                : trim((string) $item))
            ->filter(fn (string $term): bool => $term !== '')
            ->take(8)
            ->values()
            ->all();
    }

    private function canonicalKeyword(string $keyword): string
    {
        return mb_strtolower(trim(Str::ascii($keyword)));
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
        ];
    }

    /**
     * @param  array<string, mixed>  $intelligence
     * @return array<int, string>
     */
    private function limitations(string $businessName, string $locality, array $intelligence): array
    {
        $limitations = [
            'Demand is an estimate from Google keyword datasets, not actual Google Business Profile impressions, clicks or guaranteed customers.',
            'Country-level estimates come from the DataForSEO Labs keyword dataset; city-level estimates come from Google Ads keyword data where available.',
        ];

        if (($intelligence['mode'] ?? '') === 'fallback') {
            $limitations[] = 'Semantic classification was unavailable, so only conservatively validated searches are shown.';
        }

        if ($businessName === '' || $locality === '') {
            $limitations[] = 'Business identity or locality was incomplete, so brand and geographic filtering is limited.';
        }

        return $limitations;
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
