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
 * The previous demand implementation fed locality-laced seeds into the
 * DataForSEO Labs Keyword Ideas endpoint and displayed every returned term
 * without classification. Keyword Ideas is a broad-match, category-clustered
 * dataset, so that produced insurance brands, competitor coffee chains and
 * "chicago weather" next to genuinely relevant searches.
 *
 * This service reverses that: it seeds from verified category and service
 * evidence (without locality), classifies every returned candidate with a
 * deterministic layer plus the Admin AI Brain, then measures national and
 * city-level demand separately and only exposes relevant acquisition terms.
 */
class KeywordIntelligenceService
{
    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function buildPortfolio(
        array $business,
        string $locality,
        string $country,
        string $language,
        string $reference,
    ): array {
        $businessName = trim((string) ($business['business_name'] ?? ''));
        $seeds = $this->seeds($business);

        if ($seeds === []) {
            return $this->emptyPortfolio('No verified category or service evidence was available for this business.');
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
            return $this->emptyPortfolio('Keyword demand was unavailable: '.mb_substr($exception->getMessage(), 0, 180), 'provider_failure');
        }

        $candidates = $this->normalizeCandidates($this->flattenProviderItems($ideas['items']));

        if ($candidates === []) {
            return $this->emptyPortfolio('The keyword provider returned no usable candidates for this business.');
        }

        $deterministic = $this->deterministicClassification($candidates, $businessName);
        $ai = $this->aiClassification($candidates, $business, $locality, $country, $language);
        $merged = $this->mergeClassifications($candidates, $deterministic, $ai, $business, $locality, $businessName);
        $accepted = $this->accepted($merged);

        if ($accepted === []) {
            return $this->emptyPortfolio('No sufficiently relevant commercial keywords could be established from the available evidence.');
        }

        $accepted = $this->attachLocalDemand($accepted, $locality, $country, $language);

        return [
            'scope' => 'Relevant commercial keyword candidates with measured country and city demand.',
            'status' => 'available',
            'country' => $country,
            'language' => $language,
            'keywords' => $this->prioritize($accepted),
            'rejected' => $this->rejected($merged),
            'intelligence' => $ai,
            'limitations' => $this->limitations($businessName, $locality),
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function seeds(array $business): array
    {
        $category = $this->categoryKey($business);
        $services = $this->serviceTerms($business);

        return collect([$category, ...$services])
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
    private function serviceTerms(array $business): array
    {
        return collect((array) ($business['services'] ?? $business['service_items'] ?? []))
            ->map(fn ($item): string => is_array($item)
                ? trim((string) ($item['name'] ?? $item['title'] ?? ''))
                : trim((string) $item))
            ->filter(fn (string $term): bool => $term !== '')
            ->take(6)
            ->values()
            ->all();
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
    private function normalizeCandidates(array $items): array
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
            ])
            ->filter(fn (array $candidate): bool => $candidate['keyword'] !== '')
            ->values()
            ->all();
    }

    /**
     * Deterministic, cheap, safe exclusions that do not require a blacklist of
     * named brands. These run first and are never overridden by the AI.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, array<string, mixed>>
     */
    private function deterministicClassification(array $candidates, string $businessName): array
    {
        $classified = [];

        foreach ($candidates as $candidate) {
            $keyword = mb_strtolower(trim((string) $candidate['keyword']));
            $classification = null;

            if ($this->isOwnBrand($keyword, $businessName)) {
                $classification = 'own_brand';
            } elseif ($candidate['is_another_language'] === true) {
                $classification = 'unrelated';
            } elseif ($this->looksLikeEmployment($keyword)) {
                $classification = 'employment';
            } elseif ($candidate['intent'] === 'navigational' && $this->looksLikeBrandLogin($keyword)) {
                $classification = 'navigational';
            }

            if ($classification !== null) {
                $classified[$candidate['keyword']] = [
                    'classification' => $classification,
                    'relevance' => 'irrelevant',
                    'why_it_matters' => '',
                    'supported_by' => [],
                    'requires_confirmation' => false,
                    'deterministic' => true,
                ];
            }
        }

        return $classified;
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
        return preg_match('/\b(job|jobs|career|careers|hiring|vacancy|vacancies|recruit(ing|ment)?|employment|apply now)\b/i', $keyword) === 1;
    }

    private function looksLikeBrandLogin(string $keyword): bool
    {
        return preg_match('/\b(login|log in|sign in|portal|my account|app|download)\b/i', $keyword) === 1;
    }

    /**
     * Business-specific semantic relevance from the Admin AI Brain. A single
     * structured call classifies every candidate, keeping cost low and reuse
     * aligned with the existing local_search feature.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function aiClassification(array $candidates, array $business, string $locality, string $country, string $language): array
    {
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
            ];
        }

        $candidatesForAi = collect($candidates)
            ->sortByDesc(fn (array $candidate): int => (int) ($candidate['search_volume_national'] ?? 0))
            ->take(20)
            ->values()
            ->all();
        $parts = $this->prompts->composeParts($prompt, [
            'business' => json_encode($this->businessSummary($business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'locality' => trim($locality),
            'country' => $country,
            'language' => $language,
            'candidates' => json_encode(
                collect($candidatesForAi)->map(fn (array $candidate): array => [
                    'keyword' => $candidate['keyword'],
                    'intent' => $candidate['intent'],
                ])->values()->all(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $maxOutputTokens = (int) config('services.prospect_intelligence.keyword_classification_max_output_tokens', 6000);
        $reservation = null;

        try {
            $reservation = $this->aiBudgets->reserve(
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
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
            ];
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception);
            }

            return [
                'mode' => 'fallback',
                'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
            ];
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, array<string, mixed>>  $deterministic
     * @param  array<string, mixed>  $ai
     * @return array<int, array<string, mixed>>
     */
    private function mergeClassifications(array $candidates, array $deterministic, array $ai, array $business, string $locality, string $businessName): array
    {
        $aiClassifications = [];

        foreach ((array) ($ai['classifications'] ?? []) as $classification) {
            if (is_array($classification) && is_string($classification['keyword'] ?? null)) {
                $aiClassifications[mb_strtolower(trim($classification['keyword']))] = $classification;
            }
        }

        return collect($candidates)
            ->map(function (array $candidate) use ($deterministic, $aiClassifications, $business, $locality, $businessName): array {
                $key = mb_strtolower(trim((string) $candidate['keyword']));
                $classification = $deterministic[$candidate['keyword']] ?? null;

                if ($classification === null && isset($aiClassifications[$key])) {
                    $classification = $aiClassifications[$key];
                }

                if ($classification === null) {
                    $classification = $this->fallbackClassification($candidate, $business, $locality, $businessName);
                }

                return $candidate + [
                    'classification' => (string) ($classification['classification'] ?? 'unrelated'),
                    'relevance' => (string) ($classification['relevance'] ?? 'irrelevant'),
                    'why_it_matters' => (string) ($classification['why_it_matters'] ?? ''),
                    'supported_by' => array_values(array_map('strval', (array) ($classification['supported_by'] ?? []))),
                    'requires_confirmation' => (bool) ($classification['requires_confirmation'] ?? false),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function fallbackClassification(array $candidate, array $business, string $locality, string $businessName): array
    {
        if ($this->isOwnBrand(mb_strtolower((string) $candidate['keyword']), $businessName)) {
            return ['classification' => 'own_brand', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
        }

        $keyword = mb_strtolower(trim((string) $candidate['keyword']));
        $grounded = collect($this->seeds($business))
            ->map(fn ($seed): string => mb_strtolower(trim((string) $seed)))
            ->filter(fn (string $seed): bool => $seed !== '' && str_contains($keyword, $seed))
            ->isNotEmpty();
        $normalizedLocality = mb_strtolower(trim(Str::ascii($locality)));
        $localIntent = $normalizedLocality !== ''
            && (str_contains(mb_strtolower(Str::ascii($keyword)), $normalizedLocality)
                || str_contains(mb_strtolower(Str::ascii($keyword)), 'near me')
                || str_contains(mb_strtolower(Str::ascii($keyword)), 'nearby'));

        if ($grounded && in_array($candidate['intent'], ['commercial', 'transactional'], true)) {
            return ['classification' => 'acquisition', 'relevance' => 'relevant', 'why_it_matters' => 'Relevant local customer search.', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($localIntent && in_array($candidate['intent'], ['commercial', 'transactional'], true)) {
            return ['classification' => 'acquisition', 'relevance' => 'relevant', 'why_it_matters' => 'Relevant local customer search.', 'supported_by' => [], 'requires_confirmation' => false];
        }

        if ($grounded && $candidate['intent'] === 'informational') {
            return ['classification' => 'informational', 'relevance' => 'relevant', 'why_it_matters' => 'A customer question worth answering with content.', 'supported_by' => [], 'requires_confirmation' => false];
        }

        return ['classification' => 'unrelated', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false];
    }

    /**
     * @param  array<int, array<string, mixed>>  $merged
     * @return array<int, array<string, mixed>>
     */
    private function accepted(array $merged): array
    {
        return collect($merged)
            ->filter(fn (array $candidate): bool => in_array($candidate['relevance'], ['relevant', 'candidate'], true)
                && in_array($candidate['classification'], ['acquisition', 'informational', 'candidate_service'], true))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $merged
     * @return array<int, array<string, mixed>>
     */
    private function rejected(array $merged): array
    {
        return collect($merged)
            ->filter(fn (array $candidate): bool => $candidate['relevance'] === 'irrelevant')
            ->map(fn (array $candidate): array => [
                'keyword' => $candidate['keyword'],
                'classification' => $candidate['classification'],
                'intent' => $candidate['intent'],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $accepted
     * @return array<int, array<string, mixed>>
     */
    private function attachLocalDemand(array $accepted, string $locality, string $country, string $language): array
    {
        $top = array_slice($accepted, 0, 12);

        if ($top === [] || trim($locality) === '') {
            return collect($accepted)->map(fn (array $candidate): array => $candidate + ['search_volume_local' => null])->all();
        }

        try {
            $response = $this->client->keywordSearchVolumeLive(
                collect($top)->pluck('keyword')->all(),
                $locality,
                $country,
                $language,
            );
            $localVolumes = collect((array) data_get($response, 'items', []))
                ->mapWithKeys(fn (array $item): array => [
                    mb_strtolower(trim((string) ($item['keyword'] ?? ''))) => is_numeric(data_get($item, 'search_volume'))
                        ? (int) data_get($item, 'search_volume')
                        : null,
                ])
                ->all();
        } catch (Throwable) {
            $localVolumes = [];
        }

        return collect($accepted)
            ->map(function (array $candidate) use ($localVolumes): array {
                $key = mb_strtolower(trim((string) $candidate['keyword']));

                return $candidate + ['search_volume_local' => $localVolumes[$key] ?? null];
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
            ->sortByDesc(fn (array $candidate): int => (int) ($candidate['search_volume_national'] ?? 0))
            ->take($limit)
            ->values()
            ->map(function (array $candidate, int $index): array {
                $candidate['priority'] = $index + 1;
                $candidate['demand_scope'] = $candidate['search_volume_local'] !== null ? 'local' : 'national';

                return $candidate;
            })
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function limitations(string $businessName, string $locality): array
    {
        $limitations = [
            'Demand is an estimate from Google keyword datasets, not actual Google Business Profile impressions, clicks or guaranteed customers.',
            'Country-level estimates come from the DataForSEO Labs keyword dataset; city-level estimates come from Google Ads keyword data where available.',
        ];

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
            'scope' => 'Relevant commercial keyword candidates with measured country and city demand.',
            'status' => $status,
            'keywords' => [],
            'rejected' => [],
            'intelligence' => ['mode' => 'fallback', 'reason' => $reason],
            'limitations' => [$reason],
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array{category: ?string, services: array<int, string>, business_name: string}
     */
    private function businessSummary(array $business): array
    {
        return [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'category' => $this->categoryKey($business),
            'services' => $this->serviceTerms($business),
        ];
    }
}
