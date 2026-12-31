<?php

namespace App\Services\ContinuousIntelligence;

/**
 * Deterministic keyword seeds extracted from business evidence, before any AI
 * prompt. Every seed keeps its source and confirmation state, so a suggested
 * (unconfirmed) offering can be researched and questioned without ever being
 * presented as something the business offers.
 */
class KeywordSeedDiscovery
{
    public function __construct(private readonly KeywordNormalizer $normalizer) {}

    /**
     * @param  array<string, mixed>  $observation
     * @return array<int, array{keyword: string, confirmed: bool, source: string}>
     */
    public function seeds(array $observation): array
    {
        $rows = [];

        // The primary category is Google's own fact about this business, so it is a confirmed
        // local search target and is never asked about as though it were an extra service.
        $primary = (array) data_get($observation, 'business.canonical.primary', []);
        foreach ([$primary['localized_label'] ?? null, $primary['original_label'] ?? null] as $label) {
            if (is_string($label) && trim($label) !== '') {
                $this->add($rows, trim($label), true, 'primary_category');
            }
        }
        if ($rows === [] && filled($first = collect((array) data_get($observation, 'business.categories', []))->first())) {
            $this->add($rows, (string) $first, true, 'primary_category');
        }

        foreach ((array) data_get($observation, 'business.categories', []) as $category) {
            $this->add($rows, (string) $category, false, 'category');
        }

        foreach ((array) ($observation['listed_services'] ?? []) as $service) {
            $this->add($rows, (string) $service, true, 'listed_service');
        }

        foreach ((array) data_get($observation, 'owner.offered_services', []) as $service) {
            $this->add($rows, (string) $service, true, 'owner_confirmed');
        }

        foreach ((array) ($observation['website_services'] ?? []) as $service) {
            $name = is_array($service) ? (string) ($service['name'] ?? '') : (string) $service;
            $this->add($rows, $name, false, 'website');
        }

        foreach ((array) ($observation['google_terms'] ?? []) as $term) {
            $keyword = is_array($term)
                ? (string) ($term['searchKeyword'] ?? $term['keyword'] ?? $term['query'] ?? $term['value'] ?? '')
                : (string) $term;
            if (! $this->looksLikeSearch($keyword)) {
                continue;
            }
            $this->add($rows, $keyword, false, 'google_terms');
        }

        foreach ((array) ($observation['demand'] ?? []) as $row) {
            // Market demand proves people search, not that this business offers it.
            $this->add($rows, (string) ($row['keyword'] ?? ''), false, 'prior_demand');
        }

        foreach ((array) ($observation['discovered'] ?? []) as $row) {
            $this->add($rows, (string) ($row['keyword'] ?? ''), (bool) ($row['confirmed'] ?? false), 'prior');
        }

        // Competitor evidence never becomes a confirmed offering: it is only a
        // source of new searches to research.
        foreach ((array) ($observation['competitors'] ?? []) as $competitor) {
            foreach ((array) ($competitor['categories'] ?? []) as $category) {
                $this->add($rows, (string) $category, false, 'competitor_category');
            }
            foreach ((array) ($competitor['services'] ?? []) as $service) {
                $this->add($rows, (string) $service, false, 'competitor_service');
            }
            foreach ((array) data_get($competitor, 'website_info.titles', []) as $title) {
                $this->add($rows, (string) $title, false, 'competitor_website');
            }
        }

        return array_values($rows);
    }

    /**
     * Only the seeds that come from evidence the owner or Google confirmed.
     * These can enter discovery without a new question; suggested offerings stay
     * separate and are shown as unconfirmed.
     *
     * @param  array<string, mixed>  $observation
     * @return array<int, array{keyword: string, confirmed: bool, source: string}>
     */
    public function confirmedSeeds(array $observation): array
    {
        return array_values(array_filter(
            $this->seeds($observation),
            fn (array $row): bool => $row['confirmed'] === true,
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function add(array &$rows, string $keyword, bool $confirmed, string $source): void
    {
        $canonical = $this->normalizer->canonical($keyword);
        if ($canonical === '') {
            return;
        }

        // The first source that produced a phrase wins; later sources never
        // overwrite an owner decision or an already-seen spelling.
        if (! isset($rows[$canonical]) || $confirmed && ! $rows[$canonical]['confirmed']) {
            $rows[$canonical] = ['keyword' => $canonical, 'confirmed' => $confirmed, 'source' => $source];
        }
    }

    private function looksLikeSearch(string $keyword): bool
    {
        $keyword = trim($keyword);
        if ($keyword === '' || mb_strlen($keyword) > 80 || preg_match('/\pL/u', $keyword) !== 1) {
            return false;
        }
        $words = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count($words) <= 10
            && ! (count($words) === 1 && in_array($this->normalizer->fold($keyword), ['array', 'demo', 'null', 'undefined', 'test', 'sample'], true));
    }
}
