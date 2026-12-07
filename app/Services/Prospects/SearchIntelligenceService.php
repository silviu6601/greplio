<?php

namespace App\Services\Prospects;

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
            'ro' => ['cabinet stomatologic', 'clinica stomatologica'],
            'es' => ['clinica dental'],
            'de' => ['zahnklinik', 'zahnarztpraxis'],
            'fr' => ['clinique dentaire'],
            'it' => ['clinica dentistica', 'studio dentistico'],
            'pt' => ['clinica dentaria'],
            'nl' => ['tandartspraktijk'],
            'pl' => ['gabinet stomatologiczny'],
        ],
        'dentist' => [
            'ro' => ['dentist', 'cabinet stomatologic'],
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

    public function __construct(private readonly DataForSeoClient $client) {}

    /**
     * @return array{country: string, language: string, locality: string}
     */
    public function resolveContext(?string $countryCode, ?string $languageCode, ?string $locality, string $address = ''): array
    {
        $countryCode = Str::upper(trim((string) $countryCode));
        $locale = self::REGION_TO_LOCALE[$countryCode] ?? null;

        if ($locale === null) {
            $locale = $this->localeFromAddress($address);
        }

        $language = $this->normalizeLanguage($languageCode, $locale['language'] ?? 'en');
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
        $category = $this->categoryKey($business);
        $displayCategory = trim((string) (
            $business['category']
            ?? $business['primary_category']['displayName']
            ?? $business['primary_category']['name']
            ?? ''
        ));
        $locality = trim($locality);

        if ($category === null || $locality === '') {
            return [];
        }

        $terms = self::CATEGORY_TERMS[$category][$language]
            ?? self::CATEGORY_TERMS[$category]['en']
            ?? [$displayCategory !== '' ? $displayCategory : $category];
        $terms = array_values(array_filter(array_map(trim(...), $terms)));
        $primary = $terms[0] ?? $category;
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
     * Country-scoped Google keyword demand. Unavailable is reported honestly
     * and is never confused with Maps ranking or GBP impressions.
     *
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function searchDemand(array $business, string $locality, string $country, string $language, string $reference): array
    {
        $seeds = array_values(array_unique(array_filter([
            $this->categoryKey($business),
            ...($this->eligibleServiceTerms($business)),
        ])));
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
        $category = mb_strtolower(trim((string) (
            $business['category']
            ?? $business['primary_category']['displayName']
            ?? $business['primary_category']['name']
            ?? ''
        )));

        if ($category === '') {
            return null;
        }

        foreach (array_keys(self::CATEGORY_TERMS) as $key) {
            if ($category === $key || str_contains($category, $key) || str_contains($key, $category)) {
                return $key;
            }
        }

        return $category;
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
     * @return array{country: string, language: string}
     */
    private function localeFromAddress(string $address): array
    {
        $address = mb_strtolower(trim($address));
        $country = match (true) {
            str_contains($address, 'romania'), str_contains($address, ' ro') !== false => 'Romania',
            str_contains($address, 'united states'), str_contains($address, ' usa'), str_contains($address, ', il'), str_contains($address, ', ca'), str_contains($address, ', ny') => 'United States',
            str_contains($address, 'united kingdom'), str_contains($address, ' uk') !== false => 'United Kingdom',
            str_contains($address, 'spain'), str_contains($address, ' españa') !== false => 'Spain',
            str_contains($address, 'germany'), str_contains($address, ' deutschland') !== false => 'Germany',
            str_contains($address, 'france') => 'France',
            str_contains($address, 'italy'), str_contains($address, ' italia') !== false => 'Italy',
            str_contains($address, 'portugal') => 'Portugal',
            str_contains($address, 'netherlands') => 'Netherlands',
            str_contains($address, 'poland') => 'Poland',
            default => null,
        };

        if ($country === null) {
            return ['country' => 'United States', 'language' => 'en'];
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
