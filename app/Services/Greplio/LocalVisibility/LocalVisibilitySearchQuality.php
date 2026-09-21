<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationVisibilityTerm;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 31C — deterministic tracked-search quality.
 *
 * A tracked search is the unit Greplio measures and the unit a customer may
 * later be asked to act on, so a malformed phrase must never become a customer
 * opportunity ("dental dental clinic iași", "restaurant miami" for an Iași
 * business, "dataforseo test").
 *
 * Everything here is deterministic and provider-free: the same location always
 * produces the same verdict, and the AI never decides which searches are valid.
 */
class LocalVisibilitySearchQuality
{
    public const REASON_EMPTY_PHRASE = 'empty_or_near_empty_phrase';

    public const REASON_DUPLICATED_WORDS = 'duplicated_words';

    public const REASON_TOO_MANY_WORDS = 'too_many_words';

    public const REASON_STALE_GEOGRAPHY = 'stale_geography';

    public const REASON_MANGLED_GEOGRAPHY = 'mangled_geography';

    public const REASON_UNGROUNDED_CATEGORY = 'ungrounded_category';

    public const REASON_INTERNAL_WORDING = 'internal_system_wording';

    public const REASON_UNSUPPORTED_SCRIPT = 'unsupported_script';

    public const REASON_DUPLICATE_TERM = 'duplicate_term';

    public const REASON_MAXIMUM_COUNT = 'maximum_count_exceeded';

    /** Deliberately small: only unambiguous internal/developer wording. */
    private const INTERNAL_TOKENS = [
        'test', 'tests', 'testing', 'demo', 'dummy', 'sample', 'placeholder',
        'lorem', 'ipsum', 'todo', 'debug', 'internal', 'dataforseo', 'deepseek',
        'greplio', 'null', 'undefined',
    ];

    private const GENERIC_TOKENS = [
        'the', 'and', 'for', 'with', 'near', 'best', 'top', 'in', 'of', 'a',
        'location', 'area', 'market', 'search',
    ];

    public const MAX_WORDS = 6;

    /**
     * Only these provenances claim to be grounded in verified Greplio context;
     * they must therefore prove it.
     */
    public const DERIVED_SOURCE_TYPES = [
        LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY,
        LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY,
        LocationVisibilityTerm::SOURCE_LOCATION_NAME,
        LocationVisibilityTerm::SOURCE_VERIFIED_SERVICE,
    ];

    public function __construct(
        private readonly LocalVisibilityLocationTruthService $truth,
        private readonly LocationVisibilityTermService $terms,
    ) {}

    /**
     * @return array{ok: bool, reasons: array<int, string>, normalised: string}
     */
    public function auditTerm(Location $location, string $term, ?string $sourceType = null): array
    {
        $normalised = $this->normalise($term);
        $tokens = $normalised === '' ? [] : (preg_split('/\s+/', $normalised) ?: []);
        $reasons = [];

        if (count($tokens) < 2 || mb_strlen(str_replace(' ', '', $normalised)) < 5) {
            $reasons[] = self::REASON_EMPTY_PHRASE;
        }

        if (count($tokens) > self::MAX_WORDS) {
            $reasons[] = self::REASON_TOO_MANY_WORDS;
        }

        $counts = array_count_values($tokens);
        if ($counts !== [] && max($counts) > 1) {
            $reasons[] = self::REASON_DUPLICATED_WORDS;
        }

        if (array_intersect($tokens, self::INTERNAL_TOKENS) !== []) {
            $reasons[] = self::REASON_INTERNAL_WORDING;
        }

        if ($this->hasUnsupportedScript($term)) {
            $reasons[] = self::REASON_UNSUPPORTED_SCRIPT;
        }

        $trustedCity = $this->trustedCity($location);

        if ($trustedCity !== '') {
            $staleMarket = $this->staleMarketToken($location, $normalised, $trustedCity);
            if ($staleMarket !== null) {
                $reasons[] = self::REASON_STALE_GEOGRAPHY;
            } elseif ($this->looksLikeMangledGeography($normalised, $trustedCity)) {
                /* "restaurant ia i" is the city with a space pushed into it. */
                $reasons[] = self::REASON_MANGLED_GEOGRAPHY;
            }
        }

        /*
         * Customer-entered and legacy/customer-fact searches are grounded by
         * definition. Only searches Greplio derives or proposes from verified
         * context must be provably grounded in that context.
         */
        if (in_array($sourceType, self::DERIVED_SOURCE_TYPES, true)
            && $this->groundingTokens($location) !== []
            && array_intersect($tokens, $this->groundingTokens($location)) === []) {
            $reasons[] = self::REASON_UNGROUNDED_CATEGORY;
        }

        return [
            'ok' => $reasons === [],
            'reasons' => array_values(array_unique($reasons)),
            'normalised' => $normalised,
        ];
    }

    /**
     * Deterministic audit of the active search portfolio for one location.
     *
     * @return array{
     *     trusted: bool,
     *     limit: int,
     *     valid: array<int, array<string, mixed>>,
     *     rejected: array<int, array<string, mixed>>,
     *     proposed: array<int, array<string, mixed>>,
     *     oversized: bool
     * }
     */
    public function auditLocation(Location $location): array
    {
        $limit = $this->terms->termLimit();
        $active = $this->terms->activeTerms($location);
        $valid = [];
        $rejected = [];
        $seen = [];

        foreach ($active as $term) {
            $audit = $this->auditTerm($location, (string) $term->term, $term->source_type);
            $reasons = $audit['reasons'];

            if ($audit['normalised'] !== '' && isset($seen[$audit['normalised']])) {
                $reasons[] = self::REASON_DUPLICATE_TERM;
            }
            $seen[$audit['normalised']] = true;

            $row = [
                'term_id' => (int) $term->id,
                'term' => (string) $term->term,
                'source_type' => (string) $term->source_type,
                'provenance' => (string) ($term->metadata['provenance'] ?? ''),
            ];

            if ($reasons === []) {
                $valid[] = $row;

                continue;
            }

            $rejected[] = $row + ['reasons' => array_values(array_unique($reasons))];
        }

        $trusted = $this->trustedCity($location) !== '';
        $proposed = $trusted && ($rejected !== [] || count($valid) < $limit)
            ? $this->proposedReplacements($location, array_column($valid, 'term'))
            : [];

        return [
            'trusted' => $trusted,
            'limit' => $limit,
            'valid' => $valid,
            'rejected' => $rejected,
            'proposed' => $proposed,
            'oversized' => count($active) > $limit,
        ];
    }

    /**
     * Step 31C.1 — the ONE canonical eligible-search contract.
     *
     * Which tracked searches may currently feed customer intelligence? Only
     * active, well-formed, correctly-geographed, non-retired searches.
     * Every customer-facing surface and every AI evidence packet must use this
     * method instead of filtering on its own.
     *
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function eligibleTerms(Location $location): Collection
    {
        return $this->terms->activeTerms($location)
            ->filter(fn (LocationVisibilityTerm $term): bool => $this->auditTerm($location, (string) $term->term, $term->source_type)['ok'])
            ->values();
    }

    /**
     * @return array<int, int>
     */
    public function eligibleTermIds(Location $location): array
    {
        return $this->eligibleTerms($location)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Stable signature of the eligible set: a change (a search repaired,
     * retired or rejected) must invalidate stored intelligence.
     */
    public function eligibilitySignature(Location $location): string
    {
        $rows = $this->eligibleTerms($location)
            ->map(fn (LocationVisibilityTerm $term): array => [
                'id' => (int) $term->id,
                'term' => (string) $term->term,
                'source_type' => (string) $term->source_type,
            ])
            ->all();

        return hash('sha256', (string) json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Retained name for the earlier callers; the contract is identical.
     *
     * @return Collection<int, LocationVisibilityTerm>
     */
    public function validActiveTerms(Location $location): Collection
    {
        return $this->eligibleTerms($location);
    }

    /**
     * Whether a single stored term may be shown/acted on for this location.
     */
    public function isUsableTerm(Location $location, string $term, ?string $sourceType = null): bool
    {
        return $this->auditTerm($location, $term, $sourceType)['ok'];
    }

    /**
     * Deterministic repaired search set: verified derivations that pass the
     * quality gate, excluding searches already tracked.
     *
     * @param  array<int, string>  $alreadyTracked
     * @return array<int, array{term: string, source_type: string, provenance: string}>
     */
    public function proposedReplacements(Location $location, array $alreadyTracked = [], ?int $limit = null): array
    {
        $limit = $limit ?? $this->terms->termLimit();
        $existing = array_map(fn (string $term): string => $this->normalise($term), $alreadyTracked);
        $rows = [];

        foreach ($this->terms->deriveTerms($location) as $candidate) {
            $audit = $this->auditTerm($location, (string) $candidate['term'], (string) $candidate['source_type']);

            if (! $audit['ok'] || in_array($audit['normalised'], $existing, true)) {
                continue;
            }

            $existing[] = $audit['normalised'];
            $rows[] = [
                'term' => (string) $candidate['term'],
                'source_type' => (string) $candidate['source_type'],
                'provenance' => (string) $candidate['provenance'],
            ];

            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The trusted city for this location, normalised, or '' when unverified.
     */
    public function trustedCity(Location $location): string
    {
        $truth = $this->truth->forLocation($location);

        if (($truth['state'] ?? null) !== LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            return '';
        }

        return $this->normalise((string) ($truth['trusted_city'] ?? ''));
    }

    /**
     * Verified tokens a derived search must be grounded in.
     *
     * @return array<int, string>
     */
    public function groundingTokens(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $tokens = [];

        foreach ([$snapshot?->primary_category, ...((array) ($snapshot?->additional_categories ?? []))] as $category) {
            foreach ($this->tokens((string) $category) as $token) {
                $tokens[] = $token;
            }
        }

        foreach ($this->tokens((string) $location->name) as $token) {
            $tokens[] = $token;
        }

        $tokens = array_values(array_diff(array_unique($tokens), self::GENERIC_TOKENS));

        /* Categories like "bar" must match "bars". */
        $expanded = $tokens;
        foreach ($tokens as $token) {
            $expanded[] = $token.'s';
            if (str_ends_with($token, 's')) {
                $expanded[] = substr($token, 0, -1);
            }
        }

        return array_values(array_unique($expanded));
    }

    private function staleMarketToken(Location $location, string $normalisedTerm, string $trustedCity): ?string
    {
        foreach ($this->knownMarkets($location) as $market) {
            if ($market === '' || $market === $trustedCity) {
                continue;
            }

            if (str_contains($trustedCity, $market) || str_contains($market, $trustedCity)) {
                continue;
            }

            if (str_contains($normalisedTerm, $market)) {
                return $market;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function knownMarkets(Location $location): array
    {
        $markets = config('services.greplio.local_visibility.market_references', []);

        $known = [];

        foreach (array_keys(is_array($markets) ? $markets : []) as $key) {
            $known[] = $this->normalise((string) $key);
        }

        /*
         * A stored city that the verified profile does not support is the
         * market Greplio must not keep searching (the Berăria Veche case).
         */
        $known[] = $this->normalise((string) $location->city);

        return array_values(array_filter($known, fn (string $market): bool => $market !== ''));
    }

    private function hasUnsupportedScript(string $term): bool
    {
        /* Latin (with diacritics), digits, spaces and the usual punctuation. */
        return preg_match('/[^\p{Latin}\p{N}\s\'’\-\.,&\/\+\(\)]/u', $term) === 1;
    }

    /**
     * "iași" must never be stored as "ia i": the city is present, but a space
     * was pushed into it (a legacy diacritic-stripping artefact).
     */
    private function looksLikeMangledGeography(string $normalisedTerm, string $trustedCity): bool
    {
        if ($trustedCity === '' || str_contains($normalisedTerm, $trustedCity)) {
            return false;
        }

        $city = str_replace(' ', '', $trustedCity);
        $tokens = preg_split('/\s+/', $normalisedTerm) ?: [];

        for ($index = 0; $index < count($tokens) - 1; $index++) {
            $left = $tokens[$index];
            $right = $tokens[$index + 1];

            if (strlen($left) < 2 || $right === '') {
                continue;
            }

            /* The city, split across adjacent words ("ia" + "i" for "iasi"). */
            if (($left.$right === $city)
                || (str_starts_with($city, $left) && str_ends_with($city, $right))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $value): array
    {
        $normalised = $this->normalise($value);

        return $normalised === '' ? [] : array_values(array_filter(preg_split('/\s+/', $normalised) ?: []));
    }

    private function normalise(string $value): string
    {
        return Str::of($value)
            ->lower()
            ->ascii()
            ->replaceMatches('/[^a-z0-9\s]+/', ' ')
            ->squish()
            ->value();
    }
}
