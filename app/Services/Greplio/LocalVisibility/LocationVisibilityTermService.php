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
 * "category near me" assumption is made. Maximum 3 tracked searches per
 * location.
 */
class LocationVisibilityTermService
{
    private const MAX_TERMS_PER_LOCATION = 3;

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
    public function activeTerms(Location $location, int $limit = self::MAX_TERMS_PER_LOCATION): Collection
    {
        return LocationVisibilityTerm::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Resolve the terms to scan: explicit overrides win; otherwise existing
     * active terms; otherwise derive grounded defaults and persist them.
     *
     * @param  array<int, string>  $overrides
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function resolveTerms(Location $location, array $overrides = [], int $limit = self::MAX_TERMS_PER_LOCATION): Collection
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
                ->take($limit)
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

        return $this->ensureDerivedTerms($location, $limit);
    }

    /**
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function ensureDerivedTerms(Location $location, int $limit = self::MAX_TERMS_PER_LOCATION): Collection
    {
        $derived = collect($this->deriveTerms($location))
            ->take(max(1, $limit))
            ->map(function (array $row): LocationVisibilityTerm {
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
                        'metadata' => ['provenance' => $row['provenance']],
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

        $city = $this->normalizeToken((string) $location->city);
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
            $term = $this->normalizeTerm($term);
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

        return array_slice($rows, 0, self::MAX_TERMS_PER_LOCATION);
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
        return LocationVisibilityTerm::firstOrCreate(
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'term' => $this->normalizeTerm($term),
            ],
            [
                'source_type' => LocationVisibilityTerm::SOURCE_EXPLICIT,
                'is_active' => true,
                'metadata' => ['provenance' => 'Explicit operator-supplied tracked term for the Step 4A pilot.'],
            ],
        );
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

    private function normalizeTerm(string $term): string
    {
        return Str::of($term)
            ->lower()
            ->replaceMatches('/[^a-z0-9 ]/', ' ')
            ->squish()
            ->trim()
            ->toString();
    }

    private function normalizeToken(string $value): string
    {
        return $this->normalizeTerm($value);
    }
}
