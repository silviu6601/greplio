<?php

namespace App\Services\Prospects;

use App\Models\ProspectSearch;

/**
 * Builds the step-2 search focus before the full audit is started. The output
 * is reused by the full report build so the same keyword/demand provider work
 * is never paid for twice.
 */
class ProspectSearchFocusService
{
    public function __construct(
        private readonly SearchIntelligenceService $searchIntelligence,
        private readonly KeywordIntelligenceService $keywordIntelligence,
    ) {}

    /**
     * @return array{business: array<string, mixed>, context: array<string, string>, queries: array<int, string>, intelligence: array<string, mixed>, search_demand: array<string, mixed>, keywords: array<int, array<string, mixed>>, geo_area: array<string, mixed>}
     */
    public function discover(ProspectSearch $search, string $listingKey): array
    {
        $candidate = collect((array) $search->candidates)->firstWhere('key', $listingKey);

        if (! is_array($candidate)) {
            throw new ProspectIntelligenceException('listing_invalid', 'Select one of the listed public businesses.');
        }

        $business = [
            'business_name' => (string) ($candidate['name'] ?? ''),
            'category' => (string) ($candidate['category'] ?? ''),
            'address' => (string) ($candidate['address'] ?? ''),
            'place_id' => $candidate['place_id'] ?? null,
            'cid' => $candidate['cid'] ?? null,
            'latitude' => data_get($candidate, 'location.latitude'),
            'longitude' => data_get($candidate, 'location.longitude'),
            'search_context' => (array) ($candidate['search_context'] ?? []),
        ];

        $city = trim((string) ($candidate['search_context']['city'] ?? ''));
        $context = $this->searchIntelligence->resolveContext(
            null,
            null,
            $city,
            (string) ($candidate['address'] ?? ''),
            is_numeric(data_get($candidate, 'location.latitude')) ? (float) data_get($candidate, 'location.latitude') : null,
            is_numeric(data_get($candidate, 'location.longitude')) ? (float) data_get($candidate, 'location.longitude') : null,
        );
        $locality = trim((string) ($context['locality'] ?? '')) !== ''
            ? (string) $context['locality']
            : ($city !== '' ? $city : 'local service area');
        $country = (string) ($context['country'] ?? 'United States');
        $language = (string) ($context['language'] ?? 'en');

        $discovery = $this->searchIntelligence->discoverQueries($business, $locality, $country, $language);
        $searchDemand = $this->keywordIntelligence->buildPortfolio(
            $business,
            $locality,
            $country,
            $language,
            'search-focus:'.$search->uuid,
            (array) data_get($discovery, 'intelligence.candidates', []),
        );

        $keywords = $this->recommendedKeywords($searchDemand, $discovery['queries'] ?? []);
        $radiusMiles = (int) config('services.prospect_intelligence.default_radius_miles', 10);

        return [
            'business' => $business,
            'context' => [
                'locality' => $locality,
                'country' => $country,
                'language' => $language,
            ],
            'queries' => (array) ($discovery['queries'] ?? []),
            'intelligence' => (array) ($discovery['intelligence'] ?? []),
            'search_demand' => $searchDemand,
            'keywords' => $keywords,
            'geo_area' => [
                'locality' => $locality,
                'country' => $country,
                'language' => $language,
                'radius_miles' => $radiusMiles,
                'radius_meters' => (int) round($radiusMiles * 1609.344),
                'source' => 'inferred_from_public_listing',
            ],
        ];
    }

    /**
     * Up to three distinct, useful priority searches with real provider demand
     * where available. Never invents a demand figure.
     *
     * @param  array<string, mixed>  $searchDemand
     * @param  array<int, string>  $fallbackQueries
     * @return array<int, array<string, mixed>>
     */
    private function recommendedKeywords(array $searchDemand, array $fallbackQueries): array
    {
        $rows = [];
        $sources = [
            (array) data_get($searchDemand, 'geo_tracking_candidates', []),
            (array) data_get($searchDemand, 'acquisition_keywords', []),
            (array) data_get($searchDemand, 'keywords', []),
        ];

        foreach ($sources as $source) {
            foreach ($source as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $keyword = trim((string) ($row['keyword'] ?? ''));

                if ($keyword === '') {
                    continue;
                }

                $rows[$this->canonical($keyword)] = [
                    'keyword' => $keyword,
                    'intent' => (string) ($row['intent'] ?? 'commercial'),
                    'search_volume_local' => is_numeric($row['search_volume_local'] ?? null) ? (int) $row['search_volume_local'] : null,
                    'search_volume_national' => is_numeric($row['search_volume_national'] ?? null) ? (int) $row['search_volume_national'] : null,
                    'demand_scope' => (string) ($row['demand_scope'] ?? ''),
                    'provenance' => (string) ($row['provenance'] ?? 'provider'),
                    'selected' => true,
                ];
            }
        }

        foreach ($fallbackQueries as $query) {
            $keyword = trim((string) $query);

            if ($keyword === '' || isset($rows[$this->canonical($keyword)])) {
                continue;
            }

            $rows[$this->canonical($keyword)] = [
                'keyword' => $keyword,
                'intent' => 'commercial',
                'search_volume_local' => null,
                'search_volume_national' => null,
                'demand_scope' => '',
                'provenance' => 'category_fallback',
                'selected' => true,
            ];
        }

        $ordered = array_values($rows);

        return array_slice(array_map(function (array $row, int $index): array {
            $row['selected'] = $index < 3;

            return $row;
        }, $ordered, array_keys($ordered)), 0, 8);
    }

    private function canonical(string $keyword): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $keyword) ?? ''));
    }
}
