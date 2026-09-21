<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationVisibilityTerm;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Grounded tracked search term foundation (Step 4A).
 *
 * Candidate searches come ONLY from current Greplio data: GBP categories,
 * the verified location name, verified services/business facts, or explicit
 * operator terms. No keyword is invented by an LLM and no generic
 * "category near me" assumption is made. 3-5 tracked searches per location
 * via config `max_terms_per_location` (hard cap 5 — no keyword grids).
 */
class LocationVisibilityTermService
{
    private const MAX_TERMS_HARD_CAP = 5;

    public const INTENT_GENERIC_MARKET = 'generic_market';

    public const INTENT_CATEGORY_SPECIFIC = 'category_specific';

    public const INTENT_DISTINCTIVE_NAME_OVERLAP = 'distinctive_name_overlap';

    private const GENERIC_TERM_WORDS = [
        'near', 'me', 'nearby', 'best', 'top', 'good', 'great', 'cheap',
        'open', 'now', 'the', 'a', 'an', 'of', 'and', 'at', 'in', 'for',
        'with', 'around', 'close', 'closest', 'reviews', 'rating', 'ratings',
    ];

    /**
     * Active tracked terms for a location, capped at the pilot maximum.
     *
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function activeTerms(Location $location, ?int $limit = null): Collection
    {
        return LocationVisibilityTerm::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->limit($this->termLimit($limit))
            ->get();
    }

    /**
     * Resolve the terms to scan: explicit overrides win; otherwise existing
     * active terms; otherwise derive grounded defaults and persist them.
     *
     * @param  array<int, string>  $overrides
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function resolveTerms(Location $location, array $overrides = [], ?int $limit = null): Collection
    {
        $trimmedOverrides = array_values(array_filter(
            array_map(fn (mixed $term): string => trim((string) $term), $overrides),
            fn (string $term): bool => $term !== '',
        ));

        if ($trimmedOverrides !== []) {
            $terms = collect($overrides)
                ->map(fn (string $term): string => trim($term))
                ->filter(fn (string $term): bool => $this->isSupportedTerm($term))
                ->unique()
                ->take($this->termLimit($limit))
                ->map(fn (string $term): LocationVisibilityTerm => $this->upsertExplicitTerm($location, $term))
                ->values();

            // Explicit terms were supplied: if none are supported, STOP
            // rather than inventing replacements ("weak or unsupported terms
            // stop the scan").
            return $terms;
        }

        $existing = $this->activeTerms($location, $limit);
        if ($existing->isNotEmpty()) {
            return $existing;
        }

        return $this->ensureDerivedTerms($location, $this->termLimit($limit));
    }

    /**
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function ensureDerivedTerms(Location $location, ?int $limit = null): Collection
    {
        $derived = collect($this->deriveTerms($location))
            ->take($this->termLimit($limit))
            ->map(function (array $row) use ($location): LocationVisibilityTerm {
                return LocationVisibilityTerm::firstOrCreate(
                    [
                        'tenant_id' => (int) $row['tenant_id'],
                        'location_id' => (int) $row['location_id'],
                        'term' => $row['term'],
                    ],
                    [
                        'source_type' => $row['source_type'],
                        'source_id' => $row['source_id'],
                        'is_active' => true,
                        'metadata' => $this->termMetadata($location, $row['term'], $row['provenance']),
                    ],
                );
            })
            ->values();

        return $derived;
    }

    /**
     * Grounded candidate terms derived from current Greplio data.
     *
     * @return array<int, array{tenant_id: int, location_id: int, term: string, source_type: string, source_id: ?int, provenance: string}>
     */
    public function deriveTerms(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        /*
         * Step 31B.1 — never derive searches from a guessed market. The city
         * comes from the canonical trusted geography, not the stored column.
         */
        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);

        if ($truth['state'] !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            return [];
        }

        $city = $this->normalizeToken((string) ($truth['trusted_city'] ?? $location->city));
        $primary = $this->normalizeToken((string) ($snapshot?->primary_category ?? ''));
        $additional = collect($snapshot?->additional_categories ?? [])
            ->map(fn (mixed $category): string => $this->normalizeToken((string) $category))
            ->filter(fn (string $value): bool => $value !== '')
            ->values()
            ->all();
        $nameToken = $this->nameToken((string) $location->name);
        $snapshotId = $snapshot?->id;

        $rows = [];
        $seen = [];
        $push = function (string $term, string $sourceType, ?int $sourceId, string $provenance) use (&$rows, &$seen, $location): void {
            /*
             * Step 31C — never derive a phrase that repeats a token
             * ("dental dental clinic iași"): a duplicated word is not a
             * natural customer query and must not become an opportunity.
             */
            $term = $this->collapseDuplicateTokens($this->normalizeTerm($term));
            if ($term === '' || isset($seen[$term])) {
                return;
            }
            $seen[$term] = true;
            $rows[] = [
                'tenant_id' => (int) $location->tenant_id,
                'location_id' => (int) $location->id,
                'term' => $term,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'provenance' => $provenance,
            ];
        };

        if ($primary !== '' && $city !== '') {
            $push(
                "{$primary} {$city}",
                LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
                $snapshotId,
                "Derived from verified GBP primary category '{$primary}' and location city '{$city}'.",
            );
        }

        if ($nameToken !== '' && $primary !== '' && $city !== '') {
            $push(
                "{$nameToken} {$primary} {$city}",
                LocationVisibilityTerm::SOURCE_LOCATION_NAME,
                $snapshotId,
                "Derived from verified GBP business name token '{$nameToken}', primary category '{$primary}', and location city '{$city}'.",
            );
        }

        foreach (array_slice($additional, 0, 2) as $category) {
            if ($category === $primary) {
                continue;
            }
            $push(
                $nameToken !== '' ? "{$nameToken} {$category} {$city}" : "{$category} {$city}",
                LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY,
                $snapshotId,
                "Derived from verified GBP additional category '{$category}', ".($nameToken !== '' ? "business name token '{$nameToken}', " : '')."and location city '{$city}'.",
            );
        }

        return array_slice($rows, 0, $this->termLimit());
    }

    /**
     * Deterministic unsupported-term guard.
     */
    public function isSupportedTerm(string $term): bool
    {
        $trimmed = trim($term);
        if ($trimmed === '' || mb_strlen($trimmed) > 191) {
            return false;
        }

        $words = preg_split('/\s+/', $this->normalizeTerm($trimmed)) ?: [];
        $meaningful = array_values(array_filter(
            $words,
            fn (string $word): bool => ! in_array($word, self::GENERIC_TERM_WORDS, true),
        ));

        // A tracked term needs at least one meaningful category/intent word.
        return count($meaningful) >= 1;
    }

    private function upsertExplicitTerm(Location $location, string $term): LocationVisibilityTerm
    {
        $normalized = $this->normalizeTerm($term);
        $termRow = LocationVisibilityTerm::firstOrCreate(
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'term' => $normalized,
            ],
            [
                'source_type' => LocationVisibilityTerm::SOURCE_EXPLICIT,
                'is_active' => true,
                'metadata' => $this->termMetadata($location, $normalized, 'Explicit operator-supplied tracked term for the Step 4A/4A.1 pilot.'),
            ],
        );

        // Annotate intent deterministically (additive metadata; never
        // reclassifies historical snapshots).
        $metadata = is_array($termRow->metadata) ? $termRow->metadata : [];
        $metadata['intent_class'] = $this->classifyIntent($normalized, $location);
        $termRow->update(['metadata' => $metadata]);

        return $termRow;
    }

    /**
     * Deterministic intent classification (Step 4A.1).
     *
     * A term is distinctive_name_overlap when it contains a distinctive
     * normalized token from the verified business name; generic_market when
     * it is category/service + market words only; category_specific when it
     * is a category phrase without a market word. The classifier never uses
     * AI and never invents provenance.
     */
    public function classifyIntent(string $term, Location $location): string
    {
        $termWords = preg_split('/\s+/', $this->normalizeTerm($term)) ?: [];
        $nameTokens = $this->distinctiveNameTokens((string) $location->name);

        foreach ($termWords as $word) {
            if ($word !== '' && in_array($word, $nameTokens, true)) {
                return self::INTENT_DISTINCTIVE_NAME_OVERLAP;
            }
        }

        $city = $this->normalizeTerm((string) $location->city);
        if ($city !== '' && str_contains($this->normalizeTerm($term), $city)) {
            return self::INTENT_GENERIC_MARKET;
        }

        return self::INTENT_CATEGORY_SPECIFIC;
    }

    /**
     * @return array<int, string>
     */
    public function distinctiveNameTokens(string $name): array
    {
        $generic = [
            'the', 'a', 'an', 'of', 'and', 'at', 'for', 'by', 'on', 'in', '&',
            'place', 'plaza', 'square', 'center', 'centre', 'house', 'club',
            'group', 'company', 'co', 'inc', 'llc', 'ltd', 'cafe', 'bar',
            'lounge', 'restaurant', 'hotel', 'shop', 'store', 'studio',
        ];

        $tokens = preg_split('/[^a-zA-Z0-9]+/', $name) ?: [];
        $distinctive = [];

        foreach ($tokens as $token) {
            $normalized = $this->normalizeToken($token);
            if ($normalized !== '' && ! in_array($normalized, $generic, true)) {
                $distinctive[] = $normalized;
            }
        }

        return array_values(array_unique($distinctive));
    }

    /**
     * @return array<string, mixed>
     */
    private function termMetadata(Location $location, string $term, string $provenance): array
    {
        return [
            'provenance' => $provenance,
            'intent_class' => $this->classifyIntent($term, $location),
            'intent_rule' => 'deterministic: distinctive business-name token match > market words > category phrase',
        ];
    }

    private function nameToken(string $name): string
    {
        $generic = ['the', 'a', 'an', 'of', 'and', 'at', '&', 'for', 'by', 'on', 'in'];
        $tokens = preg_split('/[^a-zA-Z0-9]+/', $name) ?: [];

        foreach ($tokens as $token) {
            $normalized = $this->normalizeToken($token);
            if ($normalized !== '' && ! in_array($normalized, $generic, true)) {
                return $normalized;
            }
        }

        return '';
    }

    /**
     * Bounded, configurable tracked-term cap (hard max 5 per location).
     */
    public function termLimit(?int $limit = null): int
    {
        $configured = max(1, (int) config('services.greplio.local_visibility.max_terms_per_location', 5));

        return min($configured, self::MAX_TERMS_HARD_CAP, max(1, $limit ?? $configured));
    }

    /**
     * Collapse a phrase that repeats the same token, keeping the first mention.
     */
    private function collapseDuplicateTokens(string $term): string
    {
        $tokens = $term === '' ? [] : (preg_split('/\s+/', $term) ?: []);
        $kept = [];

        foreach ($tokens as $token) {
            if (! in_array($token, $kept, true)) {
                $kept[] = $token;
            }
        }

        return implode(' ', $kept);
    }

    private function normalizeTerm(string $term): string
    {
        return Str::of($term)
            ->lower()
            // Preserve Unicode letters (diacritics) so non-ASCII markets
            // like "iași" never get mangled into "ia i".
            ->replaceMatches('/[^\p{L}\p{N} ]/u', ' ')
            ->squish()
            ->trim()
            ->toString();
    }

    private function normalizeToken(string $value): string
    {
        return $this->normalizeTerm($value);
    }
}
