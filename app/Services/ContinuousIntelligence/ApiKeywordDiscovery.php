<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * Deterministic, provider-first keyword discovery for a recurring connected
 * business cycle. Every returned row keeps its source and stays unconfirmed;
 * the AI fallback is only used for semantic gaps. Discovery never falls back
 * to a US/en market and reports exactly which provider operations succeeded.
 */
class ApiKeywordDiscovery
{
    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly SearchIntelligenceService $search,
        private readonly KeywordNormalizer $normalizer,
        private readonly KeywordRelevanceService $relevance,
    ) {}

    /**
     * @param  array<string, mixed>  $observation
     * @return array{rows: array<int, array{keyword: string, confirmed: bool, source: string, volume: int|null}>, status: string, attempted: array<int, string>, succeeded: array<int, string>}
     */
    public function discover(array $observation, string $reference): array
    {
        $market = (array) ($observation['market'] ?? []);
        $language = (string) ($market['language'] ?? $observation['language'] ?? '');
        $city = (string) ($market['locality'] ?? $observation['city'] ?? '');
        $country = (string) ($market['country'] ?? $observation['country'] ?? '');
        $category = (string) (data_get($observation, 'business.canonical.primary.localized_label')
            ?: data_get($observation, 'business.canonical.primary.original_label')
            ?: collect((array) data_get($observation, 'business.categories', []))->first()
            ?: '');
        if ($language === '' || $country === '' || $city === '' || $category === '') {
            throw new ProspectIntelligenceException('market_unresolved', 'Recurring keyword discovery needs a resolved country, city, language and category.');
        }

        $services = array_values(array_filter(array_map(
            fn (mixed $service): string => is_array($service) ? (string) ($service['name'] ?? $service['title'] ?? '') : (string) $service,
            (array) ($observation['listed_services'] ?? []),
        )));
        $business = [
            'category' => $category,
            'services' => array_slice($services, 0, 6),
            'canonical' => data_get($observation, 'business.canonical', []),
        ];
        $terms = $this->search->seedTerms($business, $language);
        $rows = [];
        $attempted = [];
        $succeeded = [];

        Context::add('provider_reference', $reference);
        Context::add('provider_business', (string) data_get($observation, 'business.place_id', ''));
        Context::add('provider_country', $country);
        Context::add('provider_language', $language);

        if ($terms !== []) {
            $attempted[] = 'keywords_for_keywords';
            try {
                $answer = $this->client->keywordsForKeywordsLive(
                    array_slice($terms, 0, 10),
                    $country,
                    $language,
                    $city,
                    null,
                    'relevance',
                );
                $rows = [...$rows, ...$this->keywordRows($answer['items'] ?? [], 'keywords_for_keywords')];
                $succeeded[] = 'keywords_for_keywords';
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $autocompleteSeed = $terms[0] ?? null;
        if ($autocompleteSeed !== null) {
            $attempted[] = 'autocomplete';
            try {
                $answer = $this->client->autocompleteLive($autocompleteSeed, $city, $language, 'gws-wiz-serp', $country);
                $rows = [...$rows, ...$this->keywordRows(
                    array_map(fn (array $item): array => ['keyword' => $item['suggestion'] ?? ''], $answer['items'] ?? []),
                    'autocomplete',
                )];
                $succeeded[] = 'autocomplete';
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $website = (string) data_get($observation, 'business.website', '');
        if ($website !== '' && parse_url($website, PHP_URL_HOST) !== null) {
            $attempted[] = 'keywords_for_site';
            try {
                $answer = $this->client->keywordsForSiteLive($website, $country, $language, 'site', $city, null, 'relevance');
                $rows = [...$rows, ...array_values(array_filter(
                    $this->keywordRows($answer['items'] ?? [], 'keywords_for_site'),
                    fn (array $row): bool => $this->relevance->state((string) $row['keyword'], $observation, 'keywords_for_site') === KeywordRelevanceService::RELEVANT,
                ))];
                $succeeded[] = 'keywords_for_site';
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $status = $attempted === [] || $succeeded === $attempted
            ? 'completed'
            : ($succeeded === [] ? 'failed' : 'partial');

        return [
            'rows' => $this->dedupeRows($rows),
            'status' => $status,
            'attempted' => $attempted,
            'succeeded' => $succeeded,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{keyword: string, confirmed: bool, source: string, volume: int|null}>
     */
    private function keywordRows(array $items, string $source): array
    {
        return array_values(array_filter(array_map(function (array $item) use ($source): array {
            $keyword = $this->normalizer->canonical((string) ($item['keyword'] ?? $item['suggestion'] ?? ''));
            $volume = is_numeric($item['search_volume'] ?? null) ? (int) $item['search_volume'] : null;

            return $keyword === '' ? [] : ['keyword' => $keyword, 'confirmed' => false, 'source' => $source, 'volume' => $volume];
        }, $items)));
    }

    /**
     * @param  array<int, array{keyword: string, confirmed: bool, source: string, volume: int|null}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function dedupeRows(array $rows): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $kept[$row['keyword']] ??= $row;
        }

        return array_values($kept);
    }
}
