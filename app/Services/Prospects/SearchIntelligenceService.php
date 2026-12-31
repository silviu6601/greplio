<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared, deterministic search intelligence.
 *
 * This resolves the correct country, language and locality, then composes
 * commercial Maps queries in the customer's actual language. It also fetches
 * country-scoped Google keyword demand from DataForSEO Labs when authorized.
 * Demand figures are Google keyword dataset volumes, never local Maps
 * impressions, ranking positions or guaranteed customer counts.
 */
class SearchIntelligenceService
{
    /**
     * @var array<string, array{country: string, language: string}>
     */
    private const REGION_TO_LOCALE = [
        'RO' => ['country' => 'Romania', 'language' => 'ro'],
        'US' => ['country' => 'United States', 'language' => 'en'],
        'GB' => ['country' => 'United Kingdom', 'language' => 'en'],
        'ES' => ['country' => 'Spain', 'language' => 'es'],
        'DE' => ['country' => 'Germany', 'language' => 'de'],
        'FR' => ['country' => 'France', 'language' => 'fr'],
        'IT' => ['country' => 'Italy', 'language' => 'it'],
        'PT' => ['country' => 'Portugal', 'language' => 'pt'],
        'NL' => ['country' => 'Netherlands', 'language' => 'nl'],
        'PL' => ['country' => 'Poland', 'language' => 'pl'],
    ];

    /**
     * Canonical Google category -> local commercial search terms.
     *
     * @var array<string, array<string, array<int, string>>>
     */
    private const CATEGORY_TERMS = [
        'dental clinic' => [
            'ro' => ['cabinet stomatologic', 'clinica stomatologica', 'clinica dentara', 'dentist', 'stomatolog', 'medic stomatolog'],
            'es' => ['clinica dental'],
            'de' => ['zahnklinik', 'zahnarztpraxis'],
            'fr' => ['clinique dentaire'],
            'it' => ['clinica dentistica', 'studio dentistico'],
            'pt' => ['clinica dentaria'],
            'nl' => ['tandartspraktijk'],
            'pl' => ['gabinet stomatologiczny'],
        ],
        'dentist' => [
            'ro' => ['dentist', 'stomatolog', 'cabinet stomatologic', 'medic stomatolog'],
            'es' => ['dentista'],
            'de' => ['zahnarzt'],
            'fr' => ['dentiste'],
            'it' => ['dentista'],
            'pt' => ['dentista'],
            'nl' => ['tandarts'],
            'pl' => ['dentysta'],
        ],
        'coffee shop' => [
            'ro' => ['cafenea'],
            'es' => ['cafeteria'],
            'de' => ['cafe'],
            'fr' => ['cafe'],
            'it' => ['caffetteria', 'bar'],
            'pt' => ['cafeteria'],
            'nl' => ['koffiebar'],
            'pl' => ['kawiarnia'],
        ],
        'restaurant' => [
            'ro' => ['restaurant'],
            'es' => ['restaurante'],
            'de' => ['restaurant'],
            'fr' => ['restaurant'],
            'it' => ['ristorante'],
            'pt' => ['restaurante'],
            'nl' => ['restaurant'],
            'pl' => ['restauracja'],
        ],
        'hvac contractor' => [
            'ro' => ['firma instalatii HVAC', 'instalator HVAC'],
            'es' => ['empresa de climatizacion', 'instalador de aire acondicionado'],
            'de' => ['heizungsbauer', 'klimatechnik'],
            'fr' => ['chauffagiste', 'climatisation'],
            'it' => ['idraulico termoidraulico', 'climatizzazione'],
            'pt' => ['empresa de climatizacao'],
            'nl' => ['cv installateur'],
            'pl' => ['firma HVAC', 'instalator'],
        ],
        'plumber' => [
            'ro' => ['instalator'],
            'es' => ['fontanero'],
            'de' => ['klempner', 'installateur'],
            'fr' => ['plombier'],
            'it' => ['idraulico'],
            'pt' => ['canalizador', 'canalizacao'],
            'nl' => ['loodgieter'],
            'pl' => ['hydraulik'],
        ],
        'hair salon' => [
            'ro' => ['salon de coafura'],
            'es' => ['peluqueria'],
            'de' => ['friseur'],
            'fr' => ['coiffeur'],
            'it' => ['parrucchiere'],
            'pt' => ['cabeleireiro'],
            'nl' => ['kapper'],
            'pl' => ['fryzjer'],
        ],
        'beauty salon' => [
            'ro' => ['salon de infrumusetare'],
            'es' => ['salon de belleza'],
            'de' => ['kosmetikstudio'],
            'fr' => ['institut de beaute'],
            'it' => ['centro estetico'],
            'pt' => ['salao de beleza'],
            'nl' => ['schoonheidssalon'],
            'pl' => ['salon kosmetyczny'],
        ],
        'hotel' => [
            'ro' => ['hotel'],
            'es' => ['hotel'],
            'de' => ['hotel'],
            'fr' => ['hotel'],
            'it' => ['hotel'],
            'pt' => ['hotel'],
            'nl' => ['hotel'],
            'pl' => ['hotel'],
        ],
        'auto repair shop' => [
            'ro' => ['service auto'],
            'es' => ['taller mecanico'],
            'de' => ['autowerkstatt', 'kfz-werkstatt'],
            'fr' => ['garage automobile'],
            'it' => ['officina auto'],
            'pt' => ['oficina mecanica'],
            'nl' => ['autogarage'],
            'pl' => ['warsztat samochodowy'],
        ],
        'car repair and maintenance' => [
            'ro' => ['service auto'],
            'es' => ['taller de coches'],
            'de' => ['autowerkstatt'],
            'fr' => ['garage automobile'],
            'it' => ['officina auto'],
            'pt' => ['oficina mecanica'],
            'nl' => ['autogarage'],
            'pl' => ['warsztat samochodowy'],
        ],
    ];

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    /**
     * @return array{country: string, language: string, locality: string}
     */
    public function resolveContext(?string $countryCode, ?string $languageCode, ?string $locality, string $address = '', ?float $latitude = null, ?float $longitude = null): array
    {
        $preflight = app(MeasurementPreflight::class);
        $countryCode = Str::upper(trim((string) $countryCode));
        $locale = self::REGION_TO_LOCALE[$countryCode] ?? null;

        // Structured country evidence first, then explicit address wording, then
        // the coordinates. A free-text address alone never implies a country.
        if ($locale === null) {
            $locale = $this->localeFromAddress($address.' '.(string) $locality)
                ?? self::REGION_TO_LOCALE[$preflight->countryFromCoordinates($latitude, $longitude) ?? '']
                ?? null;
        }

        if ($locale === null) {
            throw new ProspectIntelligenceException(
                'unresolved_market',
                'The business market could not be established from its country, address or coordinates.',
            );
        }

        // Measurements use the language customers search in, not the interface
        // language a profile happens to be stored in.
        $code = $preflight->countryCode($locale['country']);
        $language = $this->normalizeLanguage($languageCode, $locale['language']);

        if ($code !== null && ! $preflight->supportsLanguage($code, $language)) {
            $language = $locale['language'];
        }
        $locality = trim((string) $locality);

        if ($locality === '') {
            $locality = $this->localityFromAddress($address);
        }

        return [
            'country' => $locale['country'] ?? 'United States',
            'language' => $language,
            'locality' => $locality,
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    public function localizedQueries(array $business, string $locality, string $country = 'United States', string $language = 'en'): array
    {
        $locality = $this->cityName($locality);

        if ($locality === '') {
            return [];
        }

        $terms = $this->categorySeeds($business, $language);
        if ($terms === []) {
            return [];
        }
        $primary = $terms[0] ?? '';
        $secondary = $terms[1] ?? null;
        $serviceTerms = $this->eligibleServiceTerms($business);
        $queries = [];

        foreach ([$primary, $secondary, ...$serviceTerms] as $term) {
            if ($term === null || trim((string) $term) === '') {
                continue;
            }

            foreach ($this->templates($language) as $template) {
                $queries[] = str_replace(
                    ['{term}', '{locality}'],
                    [trim((string) $term), $locality],
                    $template,
                );
            }
        }

        $queries = array_values(array_unique($queries));

        return array_slice($queries, 0, max(1, (int) config('services.prospect_intelligence.query_limit', 3)));
    }

    /**
     * Bare local-language search terms for the business's category and services,
     * without a city suffix. These are the seed terms handed to keyword APIs.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    public function seedTerms(array $business, string $language = 'en'): array
    {
        return array_values(array_unique([
            ...$this->categorySeeds($business, $language),
            ...array_map(fn (string $term): string => mb_strtolower($term), $this->eligibleServiceTerms($business)),
        ]));
    }

    /**
     * Category search seeds for one market. Official localized labels and the business's own
     * wording are authoritative. The CATEGORY_TERMS table below is a documented supplementary
     * seed hint only: it never establishes a market language, never wins over an official
     * localized label, and never falls back to English when a language is missing.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function categorySeeds(array $business, string $language): array
    {
        $localized = array_values(array_filter(array_map(trim(...), $this->localizedCategoryLabels($business))));
        $original = array_values(array_filter(array_map(trim(...), $this->originalCategoryLabels($business))));

        // Supplementary seed hints, exact category key and exact language only. No `en`
        // fallback: a missing language means the hint table has nothing to add. These hints
        // provide local search wording for the resolved market; they never decide the
        // category identity and never win over an official localized label.
        $key = $this->categoryKey($business);
        $hints = $key !== null && isset(self::CATEGORY_TERMS[$key][$language])
            ? self::CATEGORY_TERMS[$key][$language]
            : [];

        // An English provider label is not a Romanian search seed: when official localized
        // wording or a market-language hint exists, the original label is deliberately left out
        // so it cannot steer discovery toward another language.
        $seeds = $localized !== []
            ? [...$localized, ...$hints]
            : ($hints !== [] ? $hints : $original);

        return array_values(array_unique($seeds));
    }

    /**
     * Official localized labels carried by the effective business context.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function localizedCategoryLabels(array $business): array
    {
        $labels = [];
        $canonical = (array) ($business['canonical'] ?? []);
        foreach ([...array_filter([$canonical['primary'] ?? null]), ...(array) ($canonical['additional'] ?? [])] as $identity) {
            $label = is_array($identity) ? ($identity['localized_label'] ?? null) : null;
            if (is_string($label) && trim($label) !== '') {
                $labels[] = trim($label);
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * The label exactly as the provider returned it, before localization.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function originalCategoryLabels(array $business): array
    {
        $labels = [];
        $canonical = (array) ($business['canonical'] ?? []);
        foreach ([...array_filter([$canonical['primary'] ?? null]), ...(array) ($canonical['additional'] ?? [])] as $identity) {
            $label = is_array($identity) ? ($identity['original_label'] ?? null) : null;
            if (is_string($label) && trim($label) !== '') {
                $labels[] = trim($label);
            }
        }
        foreach ([$business['category'] ?? null, $business['primary_category']['displayName'] ?? null] as $label) {
            if (is_string($label) && trim($label) !== '') {
                $labels[] = trim($label);
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * Customers search for a city, not for a provider location path such as
     * "Iasi,Iasi County,Romania".
     */
    private function cityName(string $locality): string
    {
        return trim((string) Str::before(trim($locality), ','));
    }

    /**
     * Adaptive commercial keyword discovery with the deterministic category
     * dictionary retained as a safe fallback. The Admin AI Brain local_search
     * module supplies the generation prompt; the result is validated in code
     * before any query is used for provider calls.
     *
     * @param  array<string, mixed>  $business
     * @return array{queries: array<int, string>, intelligence: array<string, mixed>}
     */
    public function discoverQueries(array $business, string $locality, string $country, string $language): array
    {
        $fallback = $this->localizedQueries($business, $locality, $country, $language);
        $feature = AiBrainFeature::query()->where('key', 'local_search')->first();
        $prompt = $feature?->prompts()
            ->where('key', 'keyword_discovery')
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->first();

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return [
                'queries' => $fallback,
                'intelligence' => [
                    'mode' => 'fallback',
                    'reason' => $feature === null || $prompt === null ? 'prompt_unavailable' : 'ai_brain_disabled',
                ],
            ];
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business' => json_encode($this->businessSummary($business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'locality' => $this->cityName($locality),
            'country' => $country,
            'language' => $language,
            'fallback_queries' => implode("\n", $fallback),
        ]);
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
        $provider = $task->provider;
        $model = $task->model;
        $maxOutputTokens = (int) config('services.ai_brain.generation_max_output_tokens', 2000);
        $reservation = null;

        try {
            $reservation = $this->aiBudgets->reserve(
                $feature,
                'search_keyword_discovery',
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
                    'schema' => ProspectIntelligenceSchemas::keywords(),
                    'schema_name' => 'search_keyword_discovery',
                    'max_output_tokens' => $task->tokens($maxOutputTokens),
                    'reasoning_effort' => $task->effort('low'),
                    'timeout' => 90,
                ],
            );
            $this->aiBudgets->settleSuccess($reservation, $result);
            $candidates = (array) ($result->structured['queries'] ?? []);
            $selected = $this->validateAdaptiveQueries($candidates, $business, $locality, $language);
            $queries = $selected === [] ? $fallback : $selected;

            return [
                'queries' => $queries,
                'intelligence' => [
                    'mode' => $selected === [] ? 'fallback' : 'adaptive',
                    'prompt_id' => $prompt->getKey(),
                    'prompt_version' => $prompt->version,
                    'knowledge_version' => $feature->activeKnowledgeVersion()?->version,
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'rationale' => (string) ($result->structured['rationale'] ?? ''),
                    'candidates' => array_values(array_map(
                        fn (array $candidate): array => [
                            'query' => (string) ($candidate['query'] ?? ''),
                            'intent' => (string) ($candidate['intent'] ?? ''),
                            'supported_by' => array_values(array_map('strval', (array) ($candidate['supported_by'] ?? []))),
                        ],
                        $candidates,
                    )),
                    'selected' => $queries,
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'estimated_cost' => $result->estimatedCost,
                    'cost_basis' => $reservation->cost_basis,
                ],
            ];
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception);
            }

            return [
                'queries' => $fallback,
                'intelligence' => [
                    'mode' => 'fallback',
                    'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                    'prompt_id' => $prompt->getKey(),
                    'prompt_version' => $prompt->version,
                ],
            ];
        }
    }

    /**
     * Country-scoped Google keyword demand. Unavailable is reported honestly
     * and is never confused with Maps ranking or GBP impressions.
     *
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function searchDemand(array $business, string $locality, string $country, string $language, string $reference): array
    {
        $seeds = array_values(array_unique(array_filter($this->seedTerms($business, $language))));
        $localized = $this->localizedQueries($business, $locality, $country, $language);
        $seeds = array_values(array_unique([...$seeds, ...$localized]));

        if ($seeds === []) {
            return [
                'scope' => 'Country-scoped Google keyword dataset; not local Maps demand.',
                'status' => 'unavailable',
                'keywords' => [],
                'limitations' => ['No reliable seed keywords were available for this business.'],
            ];
        }

        try {
            $response = $this->client->keywordIdeasLive(
                array_slice($seeds, 0, 10),
                $country,
                $language,
                20,
            );
            $keywords = collect($this->flattenProviderItems($response['items']))
                ->map(fn (array $item): array => [
                    'keyword' => (string) ($item['keyword'] ?? ''),
                    'search_volume' => is_numeric($item['keyword_info']['search_volume'] ?? null)
                        ? (int) $item['keyword_info']['search_volume']
                        : null,
                    'competition' => is_numeric($item['keyword_info']['competition'] ?? null)
                        ? (float) $item['keyword_info']['competition']
                        : null,
                ])
                ->filter(fn (array $item): bool => $item['keyword'] !== '')
                ->sortByDesc('search_volume')
                ->values()
                ->all();

            return [
                'scope' => 'Country-scoped Google keyword dataset; not local Maps demand.',
                'status' => $keywords === [] ? 'unavailable' : 'available',
                'country' => $country,
                'language' => $language,
                'keywords' => $keywords,
                'limitations' => [
                    'Search volume is a country-level keyword estimate, not Google Business Profile impressions or local demand.',
                ],
            ];
        } catch (Throwable $exception) {
            return [
                'scope' => 'Country-scoped Google keyword dataset; not local Maps demand.',
                'status' => 'provider_failure',
                'keywords' => [],
                'limitations' => ['Keyword demand was unavailable: '.mb_substr($exception->getMessage(), 0, 180)],
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $business
     */
    private function categoryKey(array $business): ?string
    {
        // Canonical Google identity first: a stable id, never translated and never matched
        // by loose string similarity.
        $identity = $business['canonical_id']
            ?? $business['category_id']
            ?? $business['primary_category']['name']
            ?? null;
        if (is_string($identity) && trim($identity) !== '') {
            return $this->normalizeCategoryIdentity((string) $identity);
        }

        $label = mb_strtolower(trim((string) (
            $business['category']
            ?? $business['primary_category']['displayName']
            ?? $business['primary_category']['name']
            ?? ''
        )));

        if ($label === '') {
            return null;
        }

        // Exact, case/accent-insensitive dictionary match only. A label that merely resembles
        // another category is kept as its own label and never silently re-identified.
        $folded = mb_strtolower(trim((string) Str::ascii($label)));
        foreach (array_keys(self::CATEGORY_TERMS) as $key) {
            if ($folded === mb_strtolower(trim((string) Str::ascii($key)))) {
                return $key;
            }
        }

        return $folded;
    }

    private function normalizeCategoryIdentity(string $identity): string
    {
        $identity = trim($identity);
        if (preg_match('/gcid:[a-z0-9_]+/', $identity) === 1) {
            return $identity;
        }

        return mb_strtolower($identity);
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function eligibleServiceTerms(array $business): array
    {
        $terms = collect((array) ($business['services'] ?? $business['service_items'] ?? []))
            ->map(fn ($item): string => is_array($item)
                ? trim((string) ($item['name'] ?? $item['title'] ?? $item['description'] ?? ''))
                : trim((string) $item))
            ->filter(fn (string $term): bool => $term !== '' && ! $this->isAttributeTerm($term))
            ->values()
            ->all();

        return array_slice($terms, 0, 2);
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
            'services' => $this->eligibleServiceTerms($business),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    private function validateAdaptiveQueries(array $candidates, array $business, string $locality, string $language): array
    {
        $selected = [];
        $seen = [];
        $allowedTerms = array_values(array_filter([
            $this->categoryKey($business),
            trim((string) (
                $business['category']
                ?? $business['primary_category']['displayName']
                ?? $business['primary_category']['name']
                ?? ''
            )),
            ...$this->eligibleServiceTerms($business),
        ], fn ($term): bool => is_string($term) && $term !== ''));

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $query = trim((string) ($candidate['query'] ?? ''));
            $supportedBy = array_values(array_map('trim', array_map('strval', (array) ($candidate['supported_by'] ?? []))));

            if ($query === '' || $supportedBy === [] || isset($seen[$this->canonicalQuery($query, $language)])) {
                continue;
            }

            if (! $this->isGroundedQuery($query, $locality, $language, $allowedTerms, $supportedBy)) {
                continue;
            }

            $selected[] = $query;
            $seen[$this->canonicalQuery($query, $language)] = true;
        }

        return array_slice($selected, 0, max(1, (int) config('services.prospect_intelligence.query_limit', 3)));
    }

    private function canonicalQuery(string $query, string $language): string
    {
        return hash('sha256', mb_strtolower(trim(Str::ascii($query))));
    }

    /**
     * @param  array<int, string>  $allowedTerms
     * @param  array<int, string>  $supportedBy
     */
    private function isGroundedQuery(string $query, string $locality, string $language, array $allowedTerms, array $supportedBy): bool
    {
        $normalizedQuery = mb_strtolower(trim(Str::ascii($query)));
        $normalizedLocality = mb_strtolower(trim(Str::ascii($locality)));

        if ($normalizedLocality === '' || ! str_contains($normalizedQuery, $normalizedLocality)) {
            return false;
        }

        $normalizedAllowed = collect($allowedTerms)
            ->map(fn ($term): string => mb_strtolower(trim(Str::ascii((string) $term))))
            ->filter()
            ->values();
        $normalizedSupported = collect($supportedBy)
            ->map(fn ($term): string => mb_strtolower(trim(Str::ascii((string) $term))))
            ->filter()
            ->values();

        return $normalizedSupported->contains(function (string $term) use ($normalizedAllowed, $normalizedQuery): bool {
            return $normalizedAllowed->contains(fn (string $allowed): bool => $allowed !== ''
                    && (str_contains($normalizedQuery, $allowed) || str_contains($term, $allowed) || str_contains($allowed, $term)));
        });
    }

    private function isAttributeTerm(string $term): bool
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^a-z\s-]/i', ' ', $term)));
        $terms = [
            'appointment', 'appointments', 'book', 'booking', 'reservation', 'reservations', 'order online',
            'wifi', 'wi-fi', 'parking', 'free parking', 'patio', 'outdoor seating', 'wheelchair', 'accessible',
            'restroom', 'restrooms', 'credit cards', 'debit cards', 'contactless', 'delivery', 'takeout',
            'takeaway', 'pickup', 'curbside', 'dine-in', 'dine in', 'languages', 'breakfast', 'lunch',
            'dinner', 'happy hour', 'gift cards', 'loyalty', 'drive-thru', 'drive thru', 'tv', 'seating',
            'pet-friendly', 'dogs allowed', 'accepts new patients', 'lgbtq+ friendly', 'transgender safespace',
        ];

        if ($value === '' || in_array($value, $terms, true)) {
            return true;
        }

        return collect($terms)->contains(fn (string $t): bool => str_contains($value, $t));
    }

    /**
     * @return array<int, string>
     */
    private function templates(string $language): array
    {
        return match ($language) {
            'ro' => ['{term} {locality}', 'cel mai bun {term} {locality}', '{term} aproape de {locality}'],
            'es' => ['{term} en {locality}', 'mejor {term} en {locality}', '{term} cerca de {locality}'],
            'de' => ['{term} in {locality}', 'beste {term} in {locality}', '{term} in der Nähe von {locality}'],
            'fr' => ['{term} à {locality}', 'meilleur {term} à {locality}', '{term} près de {locality}'],
            'it' => ['{term} a {locality}', 'migliore {term} a {locality}', '{term} vicino a {locality}'],
            'pt' => ['{term} em {locality}', 'melhor {term} em {locality}', '{term} perto de {locality}'],
            'nl' => ['{term} in {locality}', 'beste {term} in {locality}', '{term} in de buurt van {locality}'],
            'pl' => ['{term} {locality}', 'najlepszy {term} {locality}', '{term} w pobliżu {locality}'],
            default => ['{term} in {locality}', 'best {term} in {locality}', '{term} near {locality}'],
        };
    }

    private function normalizeLanguage(?string $languageCode, string $fallback): string
    {
        $language = mb_strtolower(trim((string) $languageCode));

        return in_array($language, ['ro', 'es', 'de', 'fr', 'it', 'pt', 'nl', 'pl', 'en'], true)
            ? $language
            : $fallback;
    }

    /**
     * @return array{country: string, language: string}|null
     */
    private function localeFromAddress(string $address): ?array
    {
        $address = mb_strtolower(Str::ascii(trim($address)));
        $country = match (true) {
            // Romanian street wording identifies addresses that omit the country.
            (bool) preg_match('/\bromania\b|,\s*ro\s*$|\b(bulevardul|strada|soseaua|aleea|judetul)\b/', $address) => 'Romania',
            (bool) preg_match('/\bunited states\b|\busa\b|,\s*[a-z]{2}\s+\d{5}\b|,\s*(il|ca|ny)\b/', $address) => 'United States',
            (bool) preg_match('/\bunited kingdom\b|\buk\b/', $address) => 'United Kingdom',
            (bool) preg_match('/\bspain\b|\bespana\b/', $address) => 'Spain',
            (bool) preg_match('/\bgermany\b|\bdeutschland\b/', $address) => 'Germany',
            (bool) preg_match('/\bfrance\b/', $address) => 'France',
            (bool) preg_match('/\bitaly\b|\bitalia\b/', $address) => 'Italy',
            (bool) preg_match('/\bportugal\b/', $address) => 'Portugal',
            (bool) preg_match('/\bnetherlands\b/', $address) => 'Netherlands',
            (bool) preg_match('/\bpoland\b/', $address) => 'Poland',
            default => null,
        };

        if ($country === null) {
            return null;
        }

        foreach (self::REGION_TO_LOCALE as $locale) {
            if ($locale['country'] === $country) {
                return $locale;
            }
        }

        return ['country' => $country, 'language' => 'en'];
    }

    private function localityFromAddress(string $address): string
    {
        $parts = array_map(trim(...), explode(',', $address));

        foreach ($parts as $part) {
            if ($part === '' || preg_match('/^\d/', $part) === 1 || preg_match('/^strada|^str\.|^str|^aleea|^bd|^bulevardul|^sos|^nr\.|^nr\b/iu', $part) === 1) {
                continue;
            }

            return $part;
        }

        return '';
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flattenProviderItems(array $items): array
    {
        return collect($items)->flatMap(fn (array $item): array => (array) ($item['items'] ?? []))->values()->all();
    }
}
