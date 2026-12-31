<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Support\Str;

/**
 * One shared, industry-agnostic view of whether a search phrase belongs to a
 * business's own vocabulary. A phrase is only dropped as irrelevant when it has
 * no word in common with the business's categories, local category terms,
 * configured or owner-confirmed services, or the business name, and no trusted
 * provider source explains it. Provider-suggested phrases stay as unconfirmed
 * ideas; they are never promoted into confirmed offerings by this class.
 */
class KeywordRelevanceService
{
    /**
     * Sources that come from a provider or the owner's own Google evidence.
     * These are trustworthy as *suggestions* even when their words do not overlap
     * the business category (for example an orthodontic term surfaced by
     * keywords-for-keywords for a dental clinic).
     *
     * @var array<int, string>
     */
    private const TRUSTED_SOURCES = [
        'keywords_for_keywords',
        'autocomplete',
        'google_terms',
        'competitor_category',
        'competitor_service',
        'competitor_website',
        'listed_service',
        'owner_confirmed',
        'prior_demand',
        'prior',
        'evidence',
        'category',
    ];

    public function __construct(private readonly KeywordNormalizer $normalizer) {}

    /**
     * True when a phrase shares a meaningful word with the business itself.
     *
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
    public function relevant(string $keyword, array $observation, ?string $source = null): bool
    {
        if ($this->overlapsBusiness($keyword, $observation)) {
            return true;
        }

        return $source !== null && in_array($source, self::TRUSTED_SOURCES, true);
    }

    /**
     * True when a phrase names the business type itself (not a specific service),
     * for example "clinica dentara" for a dental clinic. This is used to stop
     * business-type searches from becoming meaningless service-confirmation
     * questions, while "radiografie dentara" stays a genuine service question.
     *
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
     * Reconcile one observation so rejected terms cannot stay active, be bought
     * again, or reappear merely because an older retained reading still holds them.
     *
     * @param  array<string, mixed>  $observation
     * @return array<string, mixed>
     */
    public function prune(array $observation): array
    {
        $baseline = array_map(
            fn (string $keyword): string => $this->normalizer->canonical($keyword),
            array_values(array_unique(array_map('strval', (array) ($observation['baseline_keywords'] ?? [])))),
        );
        $baseline = array_flip(array_filter($baseline, fn (string $keyword): bool => $keyword !== ''));
        $sources = collect((array) ($observation['discovered'] ?? []))->pluck('source', 'keyword')->all();
        $rejected = array_values((array) ($observation['rejected'] ?? []));

        foreach ((array) ($observation['discovered'] ?? []) as $row) {
            $keyword = (string) ($row['keyword'] ?? '');
            if ($keyword !== '' && ! isset($baseline[$this->normalizer->canonical($keyword)])
                && ! $this->relevant($keyword, $observation, (string) ($row['source'] ?? null))) {
                $rejected[] = $keyword;
            }
        }

        $keep = function (string $keyword, ?string $source = null) use ($baseline, $observation): bool {
            return $keyword !== '' && (isset($baseline[$this->normalizer->canonical($keyword)])
                || $this->relevant($keyword, $observation, $source));
        };

        $demand = (array) ($observation['demand'] ?? []);
        $observation['demand'] = array_values(array_filter(
            $demand,
            fn (array $row): bool => $keep((string) ($row['keyword'] ?? ''), (string) ($sources[(string) ($row['keyword'] ?? '')] ?? null)),
        ));
        $removedDemand = array_map(
            fn (array $row): string => (string) $row['keyword'],
            array_filter($demand, fn (array $row): bool => ! $keep((string) ($row['keyword'] ?? ''), (string) ($sources[(string) ($row['keyword'] ?? '')] ?? null))),
        );

        $ranking = (array) ($observation['ranking'] ?? []);
        $observation['ranking'] = array_filter(
            $ranking,
            fn (string $keyword): bool => $keep($keyword, (string) ($sources[$keyword] ?? null)),
            ARRAY_FILTER_USE_KEY,
        );
        $removedRanking = array_keys(array_filter(
            $ranking,
            fn (string $keyword): bool => ! $keep($keyword, (string) ($sources[$keyword] ?? null)),
            ARRAY_FILTER_USE_KEY,
        ));
        $observation['discovered'] = array_values(array_filter(
            (array) ($observation['discovered'] ?? []),
            fn (array $row): bool => $keep((string) ($row['keyword'] ?? ''), (string) ($row['source'] ?? null)),
        ));
        $observation['rejected'] = array_slice(array_values(array_unique([
            ...$rejected,
            ...$removedDemand,
            ...$removedRanking,
        ])), -config('continuous_intelligence.limits.discovered', 100));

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
                    if (mb_strlen($stem) >= 4) {
                        $roots[] = mb_substr($stem, 0, 4);
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($roots)));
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
        $prefix = mb_strlen($left) < mb_strlen($right) ? $left : $right;
        $other = $prefix === $left ? $right : $left;

        return Str::startsWith($other, $prefix);
    }
}
