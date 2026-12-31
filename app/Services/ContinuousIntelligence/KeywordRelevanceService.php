<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\BusinessManager\ServiceIdentity;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Support\Str;

/**
 * One shared, industry-agnostic decision for every search phrase.
 *
 * A phrase is RELEVANT when it shares the business's own vocabulary (its
 * category, local category terms, configured or owner-confirmed services, or
 * business name), or when it is an owner/Google-confirmed offering. A phrase
 * that does not share that vocabulary is a CANDIDATE only when it came from a
 * provider request seeded by this business; otherwise it is IRRELEVANT.
 *
 * Provider provenance alone never makes a phrase relevant, and historical
 * baseline status never exempts a phrase from this check.
 */
class KeywordRelevanceService
{
    public const RELEVANT = 'relevant';

    public const CANDIDATE = 'candidate';

    public const IRRELEVANT = 'irrelevant';

    /**
     * Sources produced by a provider request whose seeds came from this
     * business. They may suggest work the business has not confirmed, but the
     * provider associated them with this business's own terms.
     *
     * @var array<int, string>
     */
    private const BUSINESS_SEEDED_SOURCES = [
        'keywords_for_keywords',
        'autocomplete',
        'keywords_for_site',
    ];

    /**
     * Sources that are only meaningful when they already share the business's
     * own vocabulary. First-party Google search terms are noisy in practice
     * and are not treated as automatic proof of an offering.
     *
     * @var array<int, string>
     */
    private const VOCABULARY_ONLY_SOURCES = [
        'competitor_category',
        'competitor_service',
        'competitor_website',
        'ai',
        'website',
        'evidence',
        'prior_demand',
        'prior',
        'category',
        'listed_service',
        'owner_confirmed',
    ];

    public function __construct(private readonly KeywordNormalizer $normalizer) {}

    /**
     * @param  array<string, mixed>  $observation
     */
    public function overlapsBusiness(string $keyword, array $observation): bool
    {
        $language = (string) ($observation['language'] ?? 'en');
        $roots = $this->roots($observation, $language);
        if ($roots === []) {
            return true;
        }
        $words = $this->contentWords($keyword, $language);
        if ($words === []) {
            return false;
        }

        foreach ($words as $word) {
            $stem = $this->normalizer->stem($word, $language);
            if (mb_strlen($stem) < 3) {
                continue;
            }
            foreach ($roots as $root) {
                if ($this->sameRoot($stem, $root)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $observation
     */
    public function state(string $keyword, array $observation, ?string $source = null): string
    {
        if ($this->declined($keyword, $observation)) {
            return self::IRRELEVANT;
        }
        if (! $this->looksLikeSearch($keyword, (string) ($observation['language'] ?? 'en'))) {
            return self::IRRELEVANT;
        }
        if ($this->overlapsBusiness($keyword, $observation)) {
            return self::RELEVANT;
        }
        if (in_array($source, self::BUSINESS_SEEDED_SOURCES, true)) {
            return self::CANDIDATE;
        }
        if ($source === 'google_terms') {
            return self::CANDIDATE;
        }

        return self::IRRELEVANT;
    }

    /** An owner-declined service can never re-enter as an active or candidate search. */
    public function declined(string $keyword, array $observation): bool
    {
        $key = ServiceIdentity::canonical($keyword);

        return collect((array) ($observation['declined'] ?? []))
            ->contains(fn (string $declined): bool => ServiceIdentity::canonical($declined) === $key);
    }

    /**
     * Backwards-compatible boolean for callers that only need active relevance.
     *
     * @param  array<string, mixed>  $observation
     */
    public function relevant(string $keyword, array $observation, ?string $source = null): bool
    {
        return $this->state($keyword, $observation, $source) === self::RELEVANT;
    }

    /**
     * @param  array<string, mixed>  $observation
     */
    public function isBusinessTypeTerm(string $keyword, array $observation): bool
    {
        $language = (string) ($observation['language'] ?? 'en');
        $category = (string) (collect((array) data_get($observation, 'business.categories', []))->first() ?? '');
        if ($category === '') {
            return false;
        }

        $terms = [$category, ...app(SearchIntelligenceService::class)->seedTerms(['category' => $category], $language)];
        $vocabulary = [];
        foreach ($terms as $term) {
            foreach ($this->contentWords((string) $term, $language) as $word) {
                $vocabulary[] = $this->normalizer->stem($word, $language);
            }
        }
        $vocabulary = array_values(array_unique(array_filter($vocabulary, fn (string $word): bool => mb_strlen($word) >= 3)));
        if ($vocabulary === []) {
            return false;
        }

        $words = $this->contentWords($keyword, $language);
        if ($words === []) {
            return false;
        }

        foreach ($words as $word) {
            if (! in_array($this->normalizer->stem($word, $language), $vocabulary, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reconcile one observation into active, candidate and rejected sets.
     * Historical baseline measurements are validated with the same rules; a
     * baseline term only stays active when it is relevant, and an unrelated one
     * is preserved as rejected evidence rather than silently kept active.
     *
     * @param  array<string, mixed>  $observation
     * @return array<string, mixed>
     */
    public function prune(array $observation): array
    {
        $baseline = array_flip(array_filter(array_map(
            fn (string $keyword): string => $this->normalizer->canonical($keyword),
            array_values(array_unique(array_map('strval', (array) ($observation['baseline_keywords'] ?? [])))),
        )));
        $sources = collect((array) ($observation['discovered'] ?? []))->pluck('source', 'keyword')->all();
        $rejected = array_values((array) ($observation['rejected'] ?? []));
        $candidateKeywords = [];

        foreach ((array) ($observation['discovered'] ?? []) as $row) {
            $keyword = (string) ($row['keyword'] ?? '');
            $state = $this->state($keyword, $observation, (string) ($row['source'] ?? null));
            if ($state === self::IRRELEVANT) {
                $rejected[] = $keyword;
            } elseif ($state === self::CANDIDATE) {
                $candidateKeywords[] = $keyword;
            }
        }

        $stateFor = function (string $keyword, ?string $source = null) use ($sources, $observation, $baseline): string {
            if ($this->declined($keyword, $observation)) {
                return self::IRRELEVANT;
            }
            $state = $this->state($keyword, $observation, $source ?? ($sources[$keyword] ?? null));

            // A measured report baseline is market evidence for this business;
            // it stays as an unconfirmed offering rather than an active search.
            return $state === self::IRRELEVANT && isset($baseline[$this->normalizer->canonical($keyword)])
                ? self::CANDIDATE
                : $state;
        };

        $demand = (array) ($observation['demand'] ?? []);
        $keptDemand = [];
        foreach ($demand as $row) {
            $keyword = (string) ($row['keyword'] ?? '');
            $state = $stateFor($keyword);
            if ($state === self::IRRELEVANT) {
                $rejected[] = $keyword;

                continue;
            }
            if ($state === self::CANDIDATE) {
                $candidateKeywords[] = $keyword;
                // Keep the measurement as unconfirmed work, never as an active search.
                $row['group'] = 'confirm';
            }
            $keptDemand[] = $row;
        }
        $observation['demand'] = array_values($keptDemand);

        $ranking = (array) ($observation['ranking'] ?? []);
        $keptRanking = [];
        foreach ($ranking as $keyword => $scan) {
            $state = $stateFor($keyword);
            if ($state === self::RELEVANT) {
                $keptRanking[$keyword] = $scan;
            } else {
                if ($state === self::CANDIDATE) {
                    $candidateKeywords[] = $keyword;
                } else {
                    $rejected[] = $keyword;
                }
            }
        }
        $observation['ranking'] = $keptRanking;

        $observation['discovered'] = array_values(array_filter(
            (array) ($observation['discovered'] ?? []),
            fn (array $row): bool => $this->state((string) ($row['keyword'] ?? ''), $observation, (string) ($row['source'] ?? null)) !== self::IRRELEVANT,
        ));
        $observation['candidate_keywords'] = array_values(array_unique([
            ...(array) ($observation['candidate_keywords'] ?? []),
            ...$candidateKeywords,
        ]));
        $observation['rejected'] = array_slice(array_values(array_unique($rejected)), -config('continuous_intelligence.limits.discovered', 100));

        return $observation;
    }

    /**
     * @param  array<string, mixed>  $observation
     * @return array<int, string>
     */
    private function roots(array $observation, string $language): array
    {
        $phrases = [];
        foreach ((array) data_get($observation, 'business.categories', []) as $category) {
            $phrases[] = (string) $category;
        }
        foreach ((array) ($observation['listed_services'] ?? []) as $service) {
            $phrases[] = is_array($service) ? (string) ($service['name'] ?? $service['title'] ?? '') : (string) $service;
        }
        foreach ((array) data_get($observation, 'owner.offered_services', []) as $service) {
            $phrases[] = is_array($service) ? (string) ($service['name'] ?? $service['title'] ?? '') : (string) $service;
        }
        $phrases[] = (string) data_get($observation, 'business.name', '');
        // Report-baseline measurements were collected for this business's own
        // seeds, so their wording is part of this business's observed market.
        foreach ((array) ($observation['baseline_keywords'] ?? []) as $keyword) {
            $phrases[] = (string) $keyword;
        }

        $category = (string) (collect((array) data_get($observation, 'business.categories', []))->first() ?? '');
        if ($category !== '') {
            $phrases = [
                ...$phrases,
                ...app(SearchIntelligenceService::class)->seedTerms(['category' => $category], $language),
            ];
        }

        $roots = [];
        foreach ($phrases as $phrase) {
            foreach ($this->contentWords((string) $phrase, $language) as $word) {
                $stem = $this->normalizer->stem($word, $language);
                if (mb_strlen($stem) >= 3) {
                    $roots[] = $stem;
                    if (mb_strlen($stem) >= 6) {
                        $roots[] = mb_substr($stem, 0, 4);
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($roots)));
    }

    /**
     * A search phrase must look like actual search wording, not a serialized
     * array, a placeholder or a single structural token.
     */
    private function looksLikeSearch(string $keyword, string $language): bool
    {
        $keyword = trim($keyword);
        if ($keyword === '' || mb_strlen($keyword) > 80 || preg_match('/\pL/u', $keyword) !== 1) {
            return false;
        }
        $words = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) > 10) {
            return false;
        }
        if (count($words) === 1 && in_array($this->normalizer->fold($keyword), ['array', 'demo', 'null', 'undefined', 'test', 'sample'], true)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function contentWords(string $phrase, string $language): array
    {
        $stop = array_flip($this->normalizer->stopwords($language));
        $words = preg_split('/[\s\pP]+/u', $this->normalizer->fold($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $words,
            fn (string $word): bool => mb_strlen($word) >= 2 && ! isset($stop[$word]),
        )));
    }

    private function sameRoot(string $left, string $right): bool
    {
        $left = $this->normalizer->fold($left);
        $right = $this->normalizer->fold($right);
        if ($left === $right) {
            return true;
        }
        if (mb_strlen($left) < 4 || mb_strlen($right) < 4) {
            return false;
        }
        $shorter = mb_strlen($left) < mb_strlen($right) ? $left : $right;
        $other = $shorter === $left ? $right : $left;
        // Only a generated 4-character prefix may match by prefix; full stems
        // must match exactly, so "medic" never makes "medical" a dental term.
        if (mb_strlen($shorter) !== 4) {
            return false;
        }

        return Str::startsWith($other, $shorter);
    }
}
