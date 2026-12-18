<?php

namespace App\Services\Prospects;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Deterministic reading of what a search phrase adds to the business category.
 * Shared by the audit and Profile Optimization so that a place name or "near me"
 * is never proposed as a service the business offers.
 */
class QueryTaxonomy
{
    public const CATEGORY = 'category';

    public const OFFERING = 'offering';

    public const FACILITY = 'facility';

    public const GEOGRAPHIC = 'geographic';

    public const PROXIMITY = 'proximity';

    private const PROXIMITY_PATTERN = '/\b(near me|nearby|nearest|near|close to me|aproape de mine|aproape de|aproape|in apropiere|din apropiere|apropiere|langa mine|langa|in zona|cerca de mi|cerca)\b/u';

    private const FACILITY_PATTERN = '/\b(terasa|terrace|patio|parcare|parking|wifi|wi fi|wheelchair|accessible|accesibil|outdoor seating|seating|toilet|restroom|pet friendly|delivery|livrare|takeaway|takeout)\b/u';

    private const FILLER_PATTERN = '/\b(in|din|la|de|the|a|an|cu|si|and|of|for|from|pe|best|top|cel mai bun|cea mai buna|bun|buna|cheap|ieftin|ieftine|open|now|deschis|non stop)\b/u';

    private const ADMIN_AREA_PATTERN = '/\b(il|illinois|area|metro|county|state|district|region|city|zone|zona|judet|judetul|orase?|counties)\b/u';

    private const AREA_QUALIFIER_PATTERN = '/\b(downtown|midtown|uptown|loop|north side|south side|west side|east side|[a-z]+ (park|village|square|district|loop|side|point|town|city))\b/u';

    private const STREET_WORDS = '/\b(bulevardul|bd|blvd|strada|str|calea|soseaua|aleea|piata|street|st|avenue|ave|road|rd|boulevard|drive|bloc|sector|suite|unit)\b/u';

    private const ACTION_PATTERNS = [
        'installation' => '~\b(install|installation|installs|installing|replacement|replacements|replace|replacing|new system|new unit)\b~iu',
        'repair' => '~\b(repair|repairs|repairing|fix|fixing|fixes|repaire?)\b~iu',
        'maintenance' => '~\b(maintenance|maintain|maintaining|tune[- ]up|tuneups|servicing)\b~iu',
        'inspection' => '~\b(inspection|inspections|inspect|inspecting|diagnostic|diagnostics|diagnose|check[- ]up|checkup)\b~iu',
        'cleaning' => '~\b(clean|cleaning|cleaned|cleans|unclog|unclogging|drain cleaning)\b~iu',
        'emergency' => '~\b(emergency|emergencies|24[ /-]?hour|24[ /-]?7|urgent|after[- ]hours)\b~iu',
        'commercial' => '~\b(commercial|business|industrial)\b~iu',
        'residential' => '~\b(residential|home|house|household)\b~iu',
    ];

    /**
     * Generic words for the business category, in the search language and the
     * category's own words.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    public function categoryWords(array $business): array
    {
        $category = $this->normalize((string) ($business['category'] ?? data_get($business, 'primary_category.displayName', '')));
        $words = preg_split('/\s+/', $category, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $synonyms = [
            'bar' => ['bar', 'bars', 'baruri', 'barul', 'barurile'],
            'restaurant' => ['restaurant', 'restaurants', 'restaurante', 'restaurantul'],
            'coffee shop' => ['coffee', 'cafe', 'cafenea', 'cafenele', 'shop', 'shops'],
            'dentist' => ['dentist', 'dentists', 'dental', 'office', 'clinic'],
            'dental clinic' => ['dentist', 'dentists', 'dental', 'office', 'clinic'],
        ][$category] ?? [];

        return array_values(array_unique([...$words, ...$synonyms]));
    }

    /**
     * The city of a postal address. A US address ends with the state and ZIP
     * code, so the city is the part before them.
     */
    public function city(string $address): string
    {
        $segments = array_values(array_filter(array_map('trim', explode(',', $address))));

        while (count($segments) > 1 && preg_match('/^(?:[A-Z]{2}(?:\s+\d{5}(?:-\d{4})?)?|\d{5}(?:-\d{4})?|USA|United States)$/', (string) end($segments)) === 1) {
            array_pop($segments);
        }

        return (string) (end($segments) ?: '');
    }

    /**
     * Words that only say where: the city, the street area and structured
     * locality fields.
     *
     * @param  array<string, mixed>  $business
     * @return array<int, string>
     */
    public function placeWords(array $business, string $locality = ''): array
    {
        $address = implode(', ', array_filter(Arr::flatten(Arr::wrap($business['address'] ?? '')), is_string(...)));
        $text = $this->normalize($locality.' '.$address.' '.(string) ($business['locality'] ?? ''));
        $text = (string) preg_replace([self::STREET_WORDS, '/\b\w*\d\w*\b/u'], ' ', $text);

        return array_values(array_filter(
            preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $word): bool => mb_strlen($word) >= 3,
        ));
    }

    /**
     * @param  array<string, mixed>  $business
     */
    public function type(string $query, array $business, string $locality = ''): string
    {
        $text = $this->normalize($query);
        $proximity = preg_match(self::PROXIMITY_PATTERN, $text) === 1;
        $rest = (string) preg_replace([self::PROXIMITY_PATTERN, self::FILLER_PATTERN, self::ADMIN_AREA_PATTERN, self::AREA_QUALIFIER_PATTERN], ' ', $text);
        $residual = array_diff(
            preg_split('/\s+/', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            $this->categoryWords($business),
        );
        $places = $this->placeWords($business, $locality);
        $placeUsed = array_intersect($residual, $places) !== [];
        $residual = array_diff($residual, $places);

        if ($residual === []) {
            return match (true) {
                $proximity => self::PROXIMITY,
                $placeUsed => self::GEOGRAPHIC,
                default => self::CATEGORY,
            };
        }

        return preg_match(self::FACILITY_PATTERN, implode(' ', $residual)) === 1 ? self::FACILITY : self::OFFERING;
    }

    /**
     * The commercial action a service or search names, for example repair,
     * installation or maintenance. Returns null when no action word is present.
     */
    public function action(string $phrase): ?string
    {
        $text = $this->normalize($phrase);

        if ($text === '') {
            return null;
        }

        foreach (self::ACTION_PATTERNS as $action => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $action;
            }
        }

        return null;
    }

    /**
     * Two phrases are commercially compatible when they do not name two
     * different actions. A phrase without an action stays compatible with any
     * action-specific phrase so generic service names still match.
     */
    public function actionsCompatible(string $left, string $right): bool
    {
        $leftAction = $this->action($left);
        $rightAction = $this->action($right);

        return $leftAction === null || $rightAction === null || $leftAction === $rightAction;
    }

    /**
     * Only a phrase naming something beyond category and place can be a service
     * worth asking the owner about.
     *
     * @param  array<string, mixed>  $business
     */
    public function namesAnOffering(string $query, array $business, string $locality = ''): bool
    {
        return $this->type($query, $business, $locality) === self::OFFERING;
    }

    /**
     * A provider suggestion that never mentions the category or a listed
     * offering is city noise, not demand for this business.
     *
     * @param  array<string, mixed>  $business
     */
    public function mentionsBusiness(string $query, array $business): bool
    {
        $words = preg_split('/\s+/', $this->normalize($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $offerings = collect((array) ($business['services'] ?? []))
            ->map(fn (mixed $service): string => (string) (is_array($service) ? ($service['name'] ?? $service['title'] ?? '') : $service))
            ->merge((array) ($business['additional_categories'] ?? []))
            ->flatMap(fn (mixed $name): array => preg_split('/\s+/', $this->normalize(is_string($name) ? $name : ''), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->filter(fn (string $word): bool => mb_strlen($word) >= 4)
            ->all();

        return array_intersect($words, [...$this->categoryWords($business), ...$offerings]) !== [];
    }

    /**
     * Label every search by what it adds to the category, and never ask the
     * owner to confirm a place name or "near me" as if it were a service. Safe to
     * run on retained research.
     *
     * @param  array<string, mixed>  $demand
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function reassess(array $demand, array $business, string $locality = ''): array
    {
        $label = fn (array $row): array => [...$row, 'query_type' => $this->type((string) ($row['keyword'] ?? ''), $business, $locality)];

        foreach (['acquisition_keywords', 'keywords', 'informational_topics', 'geo_tracking_candidates'] as $group) {
            if (isset($demand[$group])) {
                $demand[$group] = array_map($label, (array) $demand[$group]);
            }
        }

        $services = [];
        $locationSearches = [];

        foreach (array_map($label, (array) ($demand['candidate_services'] ?? [])) as $row) {
            if (in_array($row['query_type'], [self::OFFERING, self::FACILITY], true)) {
                $services[] = $row;
            } else {
                $locationSearches[] = $row;
            }
        }

        // Earlier research set location searches aside as "not a service".
        $rejected = [];

        foreach ((array) ($demand['rejected_candidates'] ?? []) as $row) {
            if (($row['reason'] ?? null) === 'location_wording_not_a_service') {
                $locationSearches[] = $label((array) $row);
            } else {
                $rejected[] = $row;
            }
        }

        // A recognised kind of the same business (a cocktail bar for a bar) is
        // something to confirm, never unrelated.
        $kept = [];

        foreach ($rejected as $row) {
            if (($row['reason'] ?? null) === 'unrelated' && $this->isKindOfBusiness((string) ($row['keyword'] ?? ''), $business, $locality)) {
                $services[] = $label([...(array) $row, 'relevance' => 'candidate', 'classification' => 'candidate_service', 'requires_confirmation' => true]);
            } else {
                $kept[] = $row;
            }
        }

        $rejected = $kept;
        $demand['candidate_services'] = $services;

        if (isset($demand['rejected_candidates'])) {
            $demand['rejected_candidates'] = $rejected;
        }

        return $this->withOwnName($this->withLocationSearches($demand, $locationSearches, $business), $business, $locality);
    }

    /**
     * Customers who already know the business search for its name. That search
     * stays in the inventory even when a research run returns no row for it;
     * its demand is then unknown.
     *
     * @param  array<string, mixed>  $demand
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function withOwnName(array $demand, array $business, string $locality): array
    {
        $name = trim((string) ($business['business_name'] ?? ''));

        if ($name === '' || ($demand['own_brand_keywords'] ?? []) !== [] || ($demand['acquisition_keywords'] ?? []) === []) {
            return $demand;
        }

        $city = trim($locality);
        $demand['own_brand_keywords'] = [[
            'keyword' => trim($name.(str_contains($this->normalize($name), $this->normalize($city)) ? '' : ' '.$city)),
            'classification' => 'own_brand',
            'added_from_listing' => true,
            'search_volume_local' => null,
            'search_volume_national' => null,
        ]];

        return $demand;
    }

    /**
     * A word for the kind of place or experience (a jazz bar, a secret bar)
     * rather than something sold.
     */
    public function namesAVenueType(string $query): bool
    {
        return preg_match('/\b(jazz|secret|speakeasy|cocktail|wine|sports?|lounge|rooftop|karaoke|live music|themed|craft|dive)\b.*\bbar|\bbar\b.*\b(jazz|secret|speakeasy|cocktail|karaoke)\b/u', $this->normalize($query)) === 1;
    }

    /** Recognised kinds of one business category, without the city. */
    private const BUSINESS_KINDS = [
        'bar' => ['cocktail bar', 'wine bar', 'sports bar', 'lounge bar', 'beer bar'],
        'dentist' => ['cosmetic dentist', 'pediatric dentist', 'emergency dentist'],
        'dental clinic' => ['cosmetic dentist', 'pediatric dentist', 'emergency dentist'],
        'restaurant' => ['pizza restaurant', 'vegan restaurant', 'seafood restaurant'],
    ];

    /**
     * @param  array<string, mixed>  $business
     */
    private function isKindOfBusiness(string $keyword, array $business, string $locality): bool
    {
        $kinds = self::BUSINESS_KINDS[$this->normalize((string) ($business['category'] ?? ''))] ?? [];
        $city = $this->normalize($locality);
        $text = trim((string) preg_replace('/\s+/', ' ', str_replace($city === '' ? [] : [$city], ' ', $this->normalize($keyword))));

        return in_array($text, $kinds, true);
    }

    /**
     * A place or "near me" wording of the business category is a way customers
     * find the business, not a separate service that needs confirming.
     *
     * @param  array<string, mixed>  $demand
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function withLocationSearches(array $demand, array $rows, array $business): array
    {
        $known = array_map(
            fn (mixed $row): string => $this->normalize((string) data_get($row, 'keyword')),
            (array) ($demand['acquisition_keywords'] ?? []),
        );
        $categoryWords = $this->categoryWords($business);

        foreach ($rows as $row) {
            $text = $this->normalize((string) ($row['keyword'] ?? ''));

            // A bare place name is not a search for this kind of business.
            if (in_array($text, $known, true) || array_intersect(explode(' ', $text), $categoryWords) === []) {
                $demand['rejected_candidates'][] = [...$row, 'reason' => in_array($text, $known, true) ? 'duplicate_wording' : 'unrelated'];

                continue;
            }

            $known[] = $text;
            $demand['acquisition_keywords'][] = [
                ...$row,
                'classification' => 'acquisition',
                'relevance' => 'relevant',
                'requires_confirmation' => false,
                'why_it_matters' => 'A customer looking for your kind of business in a particular place. The place narrows the search; it is not a separate service.',
                'search_volume_national' => $row['search_volume_national'] ?? null,
                'search_volume_local' => $row['search_volume_local'] ?? null,
            ];
        }

        return $demand;
    }

    /**
     * Where the customer is searching from, as far as the wording says.
     *
     * @param  array<string, mixed>  $business
     */
    public function scope(string $query, array $business, string $locality = ''): string
    {
        $text = $this->normalize($query);

        if (preg_match(self::PROXIMITY_PATTERN, $text) === 1) {
            return self::PROXIMITY;
        }

        if (preg_match(self::AREA_QUALIFIER_PATTERN, $text) === 1) {
            return 'neighbourhood';
        }

        $city = preg_split('/\s+/', $this->normalize(Str::before($locality, ',')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $used = array_diff(array_intersect(explode(' ', $text), $this->placeWords($business, $locality)), $city, $this->categoryWords($business));

        return match (true) {
            $used !== [] => 'neighbourhood',
            array_intersect(explode(' ', $text), $city) !== [] => 'city',
            default => self::CATEGORY,
        };
    }

    private function normalize(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($value))));
    }
}
