<?php

namespace App\Services\GrowthReport;

use App\Models\ProspectReport;
use App\Services\ContinuousIntelligence\KeywordNormalizer;
use App\Services\ContinuousIntelligence\KeywordRelevanceService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\DataForSeo\PurchaseLedger;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use App\Services\ProfileOptimization\Score\Assessment\SearchRelevance;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Gathers the public evidence of one report. Each step is saved when it succeeds, so a retry
 * buys nothing twice. A source that fails is left out and later reads as not verified.
 */
class GrowthReportCollector
{
    public function __construct(
        private readonly GrowthReportStore $store,
        private readonly DataForSeoClient $client,
        private readonly ProspectBudgetService $budgets,
        private readonly ProfileScoreEvidence $facts,
    ) {}

    /**
     * With $resume, evidence already held is completed: new searches are proposed once, demand is bought
     * only for searches never priced, and only missing or partly failed map measurements are run.
     *
     * @return array<string, mixed>
     */
    /**
     * The most collecting this report could cost, from what is already held. Retained
     * answers in the purchase record only lower it.
     *
     * @return array{reusable: int, missing: int, screen_points: int, detail_points: int, wider_points: int, demand: float, listing: float, total: float}
     */
    public function estimate(ProspectReport $report): array
    {
        $evidence = $this->store->json($report, 'evidence.json');
        $price = config('growth_report.grid.mode') === 'standard' ? 0.0006 : 0.002;
        $screen = (int) config('growth_report.grid.screen') ** 2;
        $detail = (int) config('growth_report.grid.detail') ** 2 - $screen;
        $max = (int) config('growth_report.max_scans');
        $scope = (array) ($evidence['scan_scope'] ?? []) ?: GeographicScope::for((string) data_get($report->business_snapshot, 'category'), [], (string) $report->business_name);
        $held = (array) ($evidence['scans'] ?? []);
        $reusable = count(array_filter($held, fn (array $scan, string $keyword): bool => ($scan['radius_meters'] ?? null) === GeographicScope::forSearch($scope, $keyword)['radius'] && self::measured($scan), ARRAY_FILTER_USE_BOTH));
        $missing = max(0, ($held === [] ? $max : min($max, count($held))) - $reusable);
        $wider = max(0, min((int) config('growth_geography.wider_searches'), $reusable + $missing) - count((array) ($evidence['scans_wider'] ?? [])));
        $listing = (isset($evidence['info']) ? 0 : 0.0054) + (isset($evidence['reviews']) ? 0 : 0.003) + (isset($evidence['posts']) ? 0 : 0.003);
        $demand = isset($evidence['demand']) && $missing === 0 ? 0.0 : 0.09;
        // A held screen that disagrees with itself still gets its closer look.
        $columns = fn (array $scan): int => (int) ($scan['grid']['columns'] ?? 10);
        $detailed = count(array_filter($held, fn (array $scan): bool => $columns($scan) === (int) config('growth_report.grid.detail')));
        $toLook = count(array_filter($held, fn (array $scan): bool => $columns($scan) === (int) config('growth_report.grid.screen') && self::mixed($scan)));
        $points = ['screen_points' => $missing * $screen, 'detail_points' => min($missing + $toLook, max(0, (int) config('growth_report.grid.max_detail') - $detailed)) * $detail, 'wider_points' => $wider * $screen];

        return ['reusable' => $reusable, 'missing' => $missing] + $points + ['demand' => $demand, 'listing' => round($listing, 4),
            'total' => round(array_sum($points) * $price + $demand + $listing, 4)];
    }

    /** A screen where the places disagree is worth a closer look; one that is all the same is not. */
    public static function mixed(array $scan): bool
    {
        $seen = array_filter($scan['points'] ?? [], fn (array $p): bool => ($p['status'] ?? null) !== 'provider_failure');
        $first = count(array_filter($seen, fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3));
        $found = count(array_filter($seen, fn (array $p): bool => $p['position'] !== null));

        return $first > 0 ? $first < count($seen) : $found > 0;
    }

    public function collect(ProspectReport $report, bool $resume = false): array
    {
        $evidence = $this->store->json($report, 'evidence.json');
        $save = function (string $key, mixed $value) use (&$evidence, $report): void {
            $evidence[$key] = $value;
            $this->store->put($report, 'evidence.json', $evidence);
        };
        $business = (array) $report->business_snapshot;
        $facts = $this->facts->factsFromReport($report);
        $city = self::city((string) ($facts['address'] ?? $report->address))
            ?? throw new InvalidArgumentException('The city could not be read from the address.');
        $latitude = (float) data_get($business, 'location.latitude');
        $longitude = (float) data_get($business, 'location.longitude');
        $context = app(SearchIntelligenceService::class)->resolveContext(
            $business['country_code'] ?? null,
            $business['language_code'] ?? null,
            $city,
            (string) ($facts['address'] ?? $report->address),
            $latitude !== 0.0 ? $latitude : null,
            $longitude !== 0.0 ? $longitude : null,
        );
        $country = $context['country'];
        $language = $context['language'];
        $internal = data_get($report->source_metadata, 'authorization_mode') === 'internal_validation';
        Context::add('provider_reference', 'report:'.$report->id);
        Context::add('provider_business', (string) ($report->place_id ?: $report->cid));
        Context::add('provider_country', $country);
        Context::add('provider_language', $language);
        // Nobody waits on a report being built, so its map searches are queued when so configured.
        Context::add('maps_mode', (string) config('growth_report.grid.mode'));
        Log::info('Growth report collection starting.', ['report' => $report->id, 'estimated_provider_usd' => $this->estimate($report)['total']]);

        // Queued work the provider has not finished. The report waits for it rather than omit it.
        $pending = false;
        foreach ([
            'info' => fn () => $this->client->businessInfoByIdentityLive($city, $report->place_id, $report->cid, $language),
            'reviews' => fn () => $this->client->googleReviewsLive($city, $report->place_id, $report->cid, $language, 20),
            'posts' => fn () => $this->client->googleMyBusinessUpdatesLive($city, $report->place_id, $report->cid, $language),
        ] as $key => $call) {
            if (! isset($evidence[$key])) {
                // A step already waiting at the provider was charged to the budget when it was sent.
                $waited = in_array($key, (array) ($evidence['queued'] ?? []), true);
                $unqueue = fn () => $waited ? $save('queued', array_values(array_diff((array) $evidence['queued'], [$key]))) : null;
                try {
                    $save($key, $this->buy($report, $key, $waited ? 0.0 : 0.01, $internal, $call) + ['collected_at' => now()->toIso8601String()]);
                    $unqueue();
                } catch (Throwable $exception) {
                    if ($exception instanceof ProfileOptimizationException && $exception->category === 'provider_pending') {
                        $pending = true;
                        $save('queued', array_values(array_unique([...(array) ($evidence['queued'] ?? []), $key])));
                    } else {
                        // No longer waiting: a later purchase reserves budget again.
                        $unqueue();
                    }
                    report($exception);
                }
            }
        }
        if (! isset($evidence['info'])) {
            throw new RuntimeException('The business listing could not be read.');
        }
        if (! isset($evidence['web'])) {
            // A reader that could not run is retried next time; the report says the site was not read.
            try {
                $save('web', $this->website($report, (string) ($facts['website'] ?? '')));
            } catch (Throwable $exception) {
                report($exception);
                $evidence['web'] = [];
            }
        }

        $vertical = app(ProfileAssessment::class)->vertical((string) $facts['category']);
        $info = (array) data_get($evidence, 'info.items.0.items.0', []);
        $advertised = array_column(app(ServiceExtraction::class)->fromWebsite((array) ($evidence['web']['pages'] ?? []), $vertical), 'name');
        $region = self::state((string) ($facts['address'] ?? $report->address));

        $refresh = $resume && ! isset($evidence['discovery_refreshed']);
        if (! isset($evidence['discovery']) || $refresh) {
            // API-first: authorized keyword endpoints and actual competitors produce
            // the discoveries. The AI prompt is only a fallback for semantic gaps.
            $api = $this->apiKeywordDiscovery($report, $facts, $advertised, $city, $country, $language, $region, $internal);
            $competitorEvidence = $this->competitorEvidence($report, $facts, $city, $country, $language, $internal);
            $competitorTerms = $this->competitorTerms($competitorEvidence);
            $save('api_discovery', $api);
            $save('competitor_evidence', $competitorEvidence);

            // KeywordDiscovery::propose enforces its own approval gate and returns
            // [] when it is not allowed to run. API and competitor terms are the
            // primary deterministic source; the prompt is only a fallback.
            $ai = app(KeywordDiscovery::class)->propose([
                'category' => $facts['category'], 'additional_categories' => array_values((array) ($info['additional_categories'] ?? [])),
                'listed_services' => array_values(array_filter(array_column((array) ($info['services'] ?? []), 'title'))),
                'website_services' => $advertised,
                'comparable_listings' => array_values(array_unique(array_filter(array_column($competitorEvidence, 'category')))),
                'business_name' => $report->business_name,
                'website_page_titles' => array_values(array_filter(array_column((array) ($evidence['web']['pages'] ?? []), 'title'))),
                'listing_description' => (string) ($info['description'] ?? ''),
                'listing_attributes' => array_values(array_merge([], ...array_values(array_filter((array) data_get($info, 'attributes.available_attributes', []), is_array(...))))),
            ], $report->uuid);

            $proposed = [...$api, ...$competitorTerms, ...$ai];
            $proposed = $this->groundAiConfirmations($proposed, $facts, $language);
            $save('discovery', array_values(array_column($proposed, null, 'keyword')));
            $save('discovery_refreshed', $resume);
        }
        $price = fn (array $keywords): array => $this->buy($report, 'demand', 0.1, $internal, fn () => $this->client->keywordSearchVolumeLive($keywords, $city, $country, $language, $region));
        if (! isset($evidence['demand'])) {
            $keywords = $this->wanted($report, $facts, $advertised, $evidence, $city, $country, $language);
            try {
                $response = $price($keywords);
                $save('demand', ['source' => 'Google Ads keyword volume', 'collected_at' => now()->toIso8601String(), 'city' => $city, 'country' => $country, 'language' => $language,
                    'location_code' => $this->client->resolveAdsLocationCode($city, $country, $region), 'region' => $region, 'requested' => $keywords, 'items' => $response['items']]);
            } catch (Throwable $exception) {
                // A provider outage for one dataset must not invalidate the profile, keywords, competitors or website evidence.
                report($exception);
                // A failed request is never recorded as requested: it stays measurable when the
                // provider recovers, and its freshness timestamp must not advance.
                $save('demand', [
                    'source' => 'Google Ads keyword volume',
                    'city' => $city,
                    'country' => $country,
                    'language' => $language,
                    'location_code' => $this->client->resolveAdsLocationCode($city, $country, $region),
                    'region' => $region,
                    'requested' => [],
                    'failed' => $keywords,
                    'items' => [],
                    'unavailable' => [
                        'reason' => 'The Google Ads keyword volume endpoint could not be read for this run.',
                        'message' => $exception->getMessage(),
                        'failed_at' => now()->toIso8601String(),
                    ],
                ]);
            }
        } elseif ($resume) {
            // A previous outage is retried with the rest: nothing already priced is bought again,
            // but the keywords that failed last time are measurable once the provider is back.
            $priced = isset($evidence['demand']['unavailable']) ? [] : (array) ($evidence['demand']['requested'] ?? []);
            $new = array_values(array_diff($this->wanted($report, $facts, $advertised, $evidence, $city, $country, $language), $priced));
            if ($new !== []) {
                try {
                    $items = $price($new)['items'];
                    $save('demand', [
                        ...$evidence['demand'],
                        'collected_at' => now()->toIso8601String(),
                        'requested' => [...$priced, ...$new],
                        'failed' => array_values(array_diff((array) ($evidence['demand']['failed'] ?? []), $new)),
                        'items' => [...$evidence['demand']['items'], ...$items],
                        'unavailable' => null,
                    ]);
                } catch (Throwable $exception) {
                    // The searches already priced are still measured.
                    report($exception);
                }
            }
        }
        if (empty($evidence['intent'] ?? null) && ! empty(data_get($evidence, 'demand.items', []))) {
            $save('intent', $this->classify($report, $evidence, $country, $language));
        } elseif (empty($evidence['intent'] ?? null)) {
            $save('intent', []);
        }
        $collectedInfo = (array) data_get($evidence, 'info.items.0.items.0', []);
        if ((float) data_get($report->business_snapshot, 'location.latitude') === 0.0
            && (float) data_get($report->business_snapshot, 'location.longitude') === 0.0
            && is_numeric($collectedInfo['latitude'] ?? null)
            && is_numeric($collectedInfo['longitude'] ?? null)) {
            $report->forceFill(['business_snapshot' => [...(array) $report->business_snapshot,
                'location' => ['latitude' => (float) $collectedInfo['latitude'], 'longitude' => (float) $collectedInfo['longitude']]]])->save();
        }
        $this->scan($report, $evidence, $facts, $info, $advertised, $vertical, $internal, $save, $resume);

        return self::measuredOnly($evidence);
    }

    /**
     * An AI hypothesis never becomes an owner-confirmed offering. It may only
     * confirm the business type when the phrase is the category itself.
     *
     * @param  array<int, array{keyword: string, confirmed: bool, source?: string}>  $proposed
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, mixed>>
     */
    private function groundAiConfirmations(array $proposed, array $facts, string $language): array
    {
        $relevance = app(KeywordRelevanceService::class);
        $observation = [
            'language' => $language,
            'business' => ['categories' => [(string) $facts['category']], 'name' => ''],
        ];

        return array_map(function (array $row) use ($relevance, $observation): array {
            if (($row['source'] ?? '') === 'ai') {
                $row['confirmed'] = $relevance->isBusinessTypeTerm((string) $row['keyword'], $observation);
            }

            return $row;
        }, $proposed);
    }

    /** @return array<int, string>  keywords this report wants and has not yet been priced for */
    public function missingDemand(ProspectReport $report, array $evidence): array
    {
        if (! isset($evidence['info'])) {
            return [];
        }
        $facts = $this->facts->factsFromReport($report);
        $vertical = app(ProfileAssessment::class)->vertical((string) $facts['category']);
        $advertised = array_column(app(ServiceExtraction::class)->fromWebsite((array) ($evidence['web']['pages'] ?? []), $vertical), 'name');
        $city = (string) ($evidence['demand']['city'] ?? $report->search?->city ?? '');
        $country = (string) ($evidence['demand']['country'] ?? 'United States');
        $language = (string) ($evidence['demand']['language'] ?? 'en');

        return array_values(array_diff($this->wanted($report, $facts, $advertised, $evidence, $city, $country, $language), (array) ($evidence['demand']['requested'] ?? [])));
    }

    /**
     * The local-language search used when demand is unavailable. Official localized category
     * wording and the resolved market decide it; the English provider label is never assumed.
     *
     * @param  array<string, mixed>  $facts
     * @param  array<int, string>  $advertised
     * @return array<int, string>
     */
    private function localizedFallbackKeywords(array $facts, array $advertised, string $city, string $country, string $language): array
    {
        $queries = app(SearchIntelligenceService::class)->localizedQueries([
            'category' => (string) ($facts['category'] ?? ''),
            'services' => $advertised,
        ], $city, $country, $language);

        return array_slice($queries, 0, 1) ?: [mb_strtolower(trim((string) ($facts['category'] ?? ''))).' near me'];
    }

    /** @return array<int, string>  the searches whose demand is worth knowing for this business */
    private function wanted(ProspectReport $report, array $facts, array $advertised, array $evidence, string $city = '', string $country = 'United States', string $language = 'en'): array
    {
        $category = mb_strtolower(trim((string) $facts['category']));
        $search = app(SearchIntelligenceService::class);
        $localized = $language === 'en'
            ? ["{$category} near me", ...array_map(fn (string $s): string => mb_strtolower($s).' near me', array_slice($advertised, 0, 6))]
            : $search->localizedQueries(['category' => $facts['category'], 'services' => array_slice($advertised, 0, 6)], $city, $country, $language);

        return array_column(app(KeywordDiscovery::class)->clean(array_map(fn (string $k): array => ['keyword' => $k], [
            ...array_column(array_slice((array) data_get($report->search_demand, 'acquisition_keywords', []), 0, 12), 'keyword'),
            ...$localized,
            ...array_column($evidence['discovery'], 'keyword'),
        ])), 'keyword');
    }

    /** @return array<string, mixed> */
    public function classify(ProspectReport $report, array $evidence, ?string $country = null, ?string $language = null): array
    {
        $rows = array_map(fn (array $i): array => ['keyword' => $i['keyword'], 'search_volume_local' => $i['search_volume'] ?? null], $evidence['demand']['items']);
        $country ??= (string) ($evidence['demand']['country'] ?? 'United States');
        $language ??= (string) ($evidence['demand']['language'] ?? 'en');
        $result = app(KeywordIntelligenceService::class)->reclassify(['acquisition_keywords' => $rows], (array) $report->business_snapshot, (string) $evidence['demand']['city'], $country, $language);

        return $result['groups'] ?? $result;
    }

    /**
     * Authorized keyword APIs only: no AI and no invented keywords. Each row keeps
     * its source and stays unconfirmed until the owner or measured evidence confirms it.
     *
     * @param  array<string, mixed>  $facts
     * @param  array<int, string>  $advertised
     * @return array<int, array{keyword: string, confirmed: bool, source: string}>
     */
    private function apiKeywordDiscovery(
        ProspectReport $report,
        array $facts,
        array $advertised,
        string $city,
        string $country,
        string $language,
        ?string $region,
        bool $internal,
    ): array {
        $business = ['category' => $facts['category'], 'services' => array_slice($advertised, 0, 6)];
        $search = app(SearchIntelligenceService::class);
        $terms = $search->seedTerms($business, $language);
        $localized = $search->localizedQueries($business, $city, $country, $language);
        $rows = [];

        if ($terms !== []) {
            try {
                $answer = $this->buy($report, 'kw_for_keywords', 0.01, $internal, fn (): array => $this->client->keywordsForKeywordsLive(
                    array_slice($terms, 0, 10), $country, $language, $city, $region, 'relevance',
                ));
                $rows = [...$rows, ...$this->keywordRows($answer['items'] ?? [], 'keywords_for_keywords')];
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $autocompleteSeed = $localized[0] ?? ($terms[0] ?? null);
        if ($autocompleteSeed !== null) {
            try {
                $answer = $this->buy($report, 'kw_autocomplete', 0.002, $internal, fn (): array => $this->client->autocompleteLive($autocompleteSeed, $city, $language, 'gws-wiz-serp', $country));
                $rows = [...$rows, ...$this->keywordRows(array_map(fn (array $item): array => ['keyword' => $item['suggestion'] ?? ''], $answer['items'] ?? []), 'autocomplete')];
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $website = (string) ($facts['website'] ?? '');
        if ($website !== '' && parse_url($website, PHP_URL_HOST) !== null) {
            try {
                $answer = $this->buy($report, 'kw_for_site', 0.01, $internal, fn (): array => $this->client->keywordsForSiteLive($website, $country, $language, 'site', $city, $region));
                $siteRows = array_values(array_filter(
                    $this->keywordRows($answer['items'] ?? [], 'keywords_for_site'),
                    fn (array $row): bool => $this->siteKeywordRelevant($row['keyword'], $business, $city, $language),
                ));
                $rows = [...$rows, ...$siteRows];
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $this->dedupeRows($rows);
    }

    /**
     * Relevant local competitors discovered through Google Maps, with their public
     * categories and services read back. Their terms are reused only as keyword
     * seeds; nothing is copied into the connected profile.
     *
     * @param  array<string, mixed>  $facts
     * @return array<int, array<string, mixed>>
     */
    private function competitorEvidence(
        ProspectReport $report,
        array $facts,
        string $city,
        string $country,
        string $language,
        bool $internal,
    ): array {
        if (! (bool) config('growth_report.competitor_discovery', true)) {
            return [];
        }

        $queries = app(SearchIntelligenceService::class)->localizedQueries(
            ['category' => $facts['category'], 'services' => []],
            $city,
            $country,
            $language,
        );
        $found = [];

        foreach (array_slice($queries, 0, 3) as $query) {
            try {
                $answer = $this->buy($report, 'competitors_maps', 0.002, $internal, fn (): array => $this->client->googleMapsLiveAdvanced($query, $city, $language, 10));
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }
            foreach ((array) ($answer['items'] ?? []) as $result) {
                foreach ((array) ($result['items'] ?? []) as $item) {
                    $placeId = (string) ($item['place_id'] ?? '');
                    if ($placeId === '' || $placeId === $report->place_id) {
                        continue;
                    }
                    $found[$placeId] ??= [
                        'name' => (string) ($item['title'] ?? ''),
                        'place_id' => $placeId,
                        'category' => $item['category'] ?? null,
                        // DataForSEO Maps returns `url` and `domain`; `website` is not a documented field.
                        'website' => $item['url'] ?? $item['domain'] ?? $item['website'] ?? null,
                        'domain' => $item['domain'] ?? null,
                        'cid' => $item['cid'] ?? null,
                        'categories' => [],
                        'services' => [],
                        'queries' => [],
                    ];
                    $found[$placeId]['queries'][] = $query;
                }
            }
        }

        // Read the public listing of the most visible few, so their categories and
        // services become evidence-backed seeds rather than one map category.
        foreach (array_slice(array_values($found), 0, 3) as $index => $profile) {
            try {
                $info = (array) data_get($this->buy($report, 'competitor_info', 0.0054, $internal, fn (): array => $this->client->businessInfoByIdentityLive($city, $profile['place_id'], null, $language)), 'items.0.items.0', []);
                if ($info !== []) {
                    $profile['categories'] = array_values(array_filter([$info['category'] ?? null, ...(array) ($info['additional_categories'] ?? [])]));
                    $profile['services'] = array_values(array_filter(array_column((array) ($info['services'] ?? []), 'title')));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
            $found[array_keys($found)[$index]] = $profile;
        }

        return array_values($found);
    }

    /**
     * @param  array<int, array<string, mixed>>  $competitors
     * @return array<int, array{keyword: string, confirmed: bool, source: string}>
     */
    private function competitorTerms(array $competitors): array
    {
        $rows = [];
        foreach ($competitors as $competitor) {
            foreach ((array) ($competitor['categories'] ?? []) as $category) {
                $rows[] = ['keyword' => mb_strtolower(trim((string) $category)), 'confirmed' => false, 'source' => 'competitor_category'];
            }
            foreach ((array) ($competitor['services'] ?? []) as $service) {
                $rows[] = ['keyword' => mb_strtolower(trim((string) $service)), 'confirmed' => false, 'source' => 'competitor_service'];
            }
        }

        return $this->dedupeRows($rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{keyword: string, confirmed: bool, source: string, volume: int|null}>
     */
    private function keywordRows(array $items, string $source): array
    {
        return array_values(array_filter(array_map(function (array $item) use ($source): array {
            $keyword = trim((string) ($item['keyword'] ?? $item['suggestion'] ?? ''));
            $volume = is_numeric($item['search_volume'] ?? null) ? (int) $item['search_volume'] : null;

            return $keyword === '' ? [] : ['keyword' => mb_strtolower($keyword), 'confirmed' => false, 'source' => $source, 'volume' => $volume];
        }, $items)));
    }

    /**
     * Website keyword suggestions can name the hosting or template behind a
     * placeholder site. Only a suggestion that shares a meaningful word with the
     * business's category, services or city is kept.
     *
     * @param  array<string, mixed>  $business
     */
    private function siteKeywordRelevant(string $keyword, array $business, string $city, string $language): bool
    {
        $normalizer = app(KeywordNormalizer::class);
        $folded = $normalizer->fold($keyword);
        $cityFolded = $normalizer->fold($city);

        if ($cityFolded !== '' && str_contains($folded, $cityFolded)) {
            return true;
        }

        $terms = [
            ...app(SearchIntelligenceService::class)->seedTerms($business, $language),
            ...array_map(strval(...), (array) ($business['services'] ?? [])),
        ];
        $words = preg_split('/\s+/u', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($terms as $term) {
            foreach (preg_split('/\s+/u', $normalizer->fold((string) $term), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $termWord) {
                if (mb_strlen($termWord) < 4) {
                    continue;
                }
                foreach ($words as $word) {
                    if (mb_substr($word, 0, 6) === mb_substr($termWord, 0, 6)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{keyword: string, confirmed: bool, source: string, volume?: int|null}>  $rows
     * @return array<int, array{keyword: string, confirmed: bool, source: string, volume?: int|null}>
     */
    private function dedupeRows(array $rows): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $keyword = mb_strtolower(trim((string) $row['keyword']));
            if ($keyword === '' || mb_strlen($keyword) > 80) {
                continue;
            }
            // The first, cheapest source wins; a later source never overwrites it.
            $kept[$keyword] ??= ['keyword' => $keyword, 'confirmed' => false, 'source' => $row['source']] + (array_key_exists('volume', $row) ? ['volume' => $row['volume']] : []);
        }

        return array_values($kept);
    }

    /** Measures the searches with the most demand among those a customer of this business would use. */
    private function scan(ProspectReport $report, array $evidence, array $facts, array $info, array $advertised, ?string $vertical, bool $internal, \Closure $save, bool $resume = false): void
    {
        $business = (array) $report->business_snapshot;
        $offerings = [(string) $facts['category'], ...array_map(strval(...), (array) ($info['additional_categories'] ?? [])), ...$advertised, (string) ($facts['address'] ?? '')];
        $rows = app(SearchDemand::class)->rows($evidence['demand']['items'] ?? [], $evidence['intent'], [], $offerings, $advertised, (string) $facts['category']);
        $rows = self::unconfirmed($rows, $evidence);
        $rows = array_filter($rows, fn (array $row): bool => in_array($row['group'], ['customer', 'confirm'], true) && ($row['volume'] ?? 0) > 0);
        $rows = app(SearchDemand::class)->distinct(array_values($rows), (string) $evidence['demand']['city']);
        usort($rows, fn (array $a, array $b): int => [$a['group'] === 'confirm', -$a['volume']] <=> [$b['group'] === 'confirm', -$b['volume']]);
        $keywords = self::distinctIntents($rows, (string) $facts['category'], config('growth_report.max_scans'), (string) $evidence['demand']['city'], (string) $report->business_name);
        // A business with no measurable demand is still shown where it stands for its own category.
        // The default seed uses the resolved search language, never the English provider label.
        $heldScans = (array) ($evidence['scans'] ?? []);
        $keywords = $keywords ?: ($resume && $heldScans !== [] ? array_keys($heldScans) : $this->localizedFallbackKeywords($facts, $advertised, (string) ($evidence['demand']['city'] ?? ''), (string) ($evidence['demand']['country'] ?? 'United States'), (string) ($evidence['demand']['language'] ?? 'en')));

        $lat = (float) data_get($business, 'location.latitude');
        $lng = (float) data_get($business, 'location.longitude');
        if ($lat === 0.0 && $lng === 0.0) {
            $save('scans_unavailable', ['reason' => 'no_map_position', 'at' => now()->toIso8601String()]);

            return;
        }
        $context = app(SearchIntelligenceService::class)->resolveContext($business['country_code'] ?? null, null, (string) $business['address'], (string) $business['address'], $lat, $lng);
        $scope = GeographicScope::for((string) $facts['category'], array_map(strval(...), (array) ($info['additional_categories'] ?? [])), (string) $report->business_name);
        $save('scan_scope', $scope);
        $radius = fn (string $keyword): int => GeographicScope::forSearch($scope, $keyword)['radius'];
        $screen = (int) config('growth_report.grid.screen');
        $measure = function (string $keyword, int $meters, ?array $held, ?int $size = null) use ($report, $business, $context, $lat, $lng, $internal, $resume, $screen, &$pending): ?array {
            $same = $held !== null && ($held['radius_meters'] ?? $meters) === $meters;
            // What is held is never traded for a coarser grid; a resume completes it at its own size.
            // A grid that never measured holds nothing, so it does not set the size.
            $columns = $same && self::measured($held) ? (int) ($held['grid']['columns'] ?? (int) sqrt(count($held['points']))) : 0;
            $size = max($size ?? $screen, $columns);
            if ($same && self::measured($held) && $columns >= $size && (! $resume || self::failedPoints($held) === 0 || $columns > (int) config('growth_report.grid.detail')) && ! self::pending($held)) {
                return $held;
            }
            try {
                $scan = app(GeographicRankingScanService::class)->scan($keyword, (string) $business['address'], [$lat, $lng], $business, $context['language'], $meters,
                    internalValidation: $internal, reference: "growth-scan:{$report->uuid}:".md5($keyword.$meters.'x'.$size).($held !== null && $resume ? ':'.now()->format('YmdHi') : ''), country: $context['country'], gridColumns: $size, gridRows: $size);
            } catch (Throwable $exception) {
                report($exception);

                return $held;
            }
            $pending = $pending || self::pending($scan);

            // A failed measurement never replaces a better one of the same area.
            return $same && ($columns > $size || ($columns === $size && self::failedPoints($scan) >= self::failedPoints($held)) || ! self::measured($scan) && self::measured($held)) ? $held : $scan;
        };

        $scans = (array) ($evidence['scans'] ?? []);
        $rebaseline = $resume && array_filter($scans, fn (array $scan, string $keyword): bool => isset($scan['radius_meters']) && $scan['radius_meters'] !== $radius($keyword), ARRAY_FILTER_USE_BOTH) !== [];
        // A new area is a new baseline: the old measurements stay in use until the new set is whole.
        $set = $rebaseline ? (array) ($evidence['scans_next'] ?? []) + array_filter($scans, fn (array $scan, string $keyword): bool => ($scan['radius_meters'] ?? null) === $radius($keyword), ARRAY_FILTER_USE_BOTH) : $scans;
        // A search added without a re-baseline is measured over the area the report already uses.
        $area = function (string $keyword) use ($rebaseline, $scans, $radius, $scope): int {
            // Catering and the dining room are different areas, so each follows its own kind.
            foreach ($rebaseline ? [] : $scans as $held => $scan) {
                if (GeographicScope::forSearch($scope, (string) $held)['type'] === GeographicScope::forSearch($scope, $keyword)['type']) {
                    return (int) ($scan['radius_meters'] ?? $radius($keyword));
                }
            }

            return $radius($keyword);
        };
        foreach ($keywords as $keyword) {
            // Without a change of baseline, a search keeps the area it was first measured over.
            $meters = $rebaseline ? $radius($keyword) : (int) ($set[$keyword]['radius_meters'] ?? $area($keyword));
            $scan = $measure($keyword, $meters, $set[$keyword] ?? null);
            if ($scan !== null && $scan !== ($set[$keyword] ?? null)) {
                $set[$keyword] = $scan;
                $save($rebaseline ? 'scans_next' : 'scans', $set);
            }
        }
        // Closer look, in order of demand, only where the screen disagrees with itself. The
        // coarse points are part of the finer grid, so they are not bought twice.
        $detail = (int) config('growth_report.grid.detail');
        // The limit is per report, so a retry does not add more.
        $closer = count(array_filter(array_intersect_key($set, array_flip($keywords)), fn (array $scan): bool => (int) ($scan['grid']['columns'] ?? 10) === $detail));
        foreach ($keywords as $keyword) {
            $scan = $set[$keyword] ?? null;
            if ($closer >= (int) config('growth_report.grid.max_detail') || $scan === null || (int) ($scan['grid']['columns'] ?? 10) !== $screen || ! self::measured($scan) || ! self::mixed($scan)) {
                continue;
            }
            $closer++;
            $finer = $measure($keyword, (int) $scan['radius_meters'], $scan, $detail);
            if ($finer !== $scan) {
                $set[$keyword] = $finer;
                $save($rebaseline ? 'scans_next' : 'scans', $set);
            }
        }
        if ($rebaseline && array_filter($keywords, fn (string $k): bool => ! isset($set[$k]) || ! self::measured($set[$k])) === []) {
            $save('baselines', [...(array) ($evidence['baselines'] ?? []), ['replaced_at' => now()->toIso8601String(), 'scans' => $scans]]);
            $save('scans', $scans = $set);
            $save('scans_next', []);
        } elseif (! $rebaseline) {
            $scans = $set;
        }

        // The wider area is measured beside the main one and never mixed into the report's figures.
        $wider = (array) ($evidence['scans_wider'] ?? []);
        foreach (array_slice($keywords, 0, (int) config('growth_geography.wider_searches')) as $keyword) {
            if (! isset($scans[$keyword]) || ! self::measured($scans[$keyword])) {
                continue;
            }
            $scan = $measure($keyword, GeographicScope::forSearch($scope, $keyword)['wider'], $wider[$keyword] ?? null);
            if ($scan !== null && $scan !== ($wider[$keyword] ?? null)) {
                $wider[$keyword] = $scan;
                $save('scans_wider', $wider);
            }
        }
        $save('scans', $scans);
        // Queued work is kept as held evidence, never mistaken for absence: completed scans stay
        // visible, pending ones are labelled, and the report finishes without the all-or-nothing wait.
        if ($pending) {
            $save('scans_pending', array_values(array_unique([
                ...(array) ($evidence['scans_pending'] ?? []),
                ...array_keys(array_filter($scans, self::pending(...))),
            ])));
        }
        if (array_filter($scans, self::measured(...)) === []) {
            $save('scans_unavailable', [
                'reason' => $pending ? 'provider_pending' : 'No map measurement could be completed for this run.',
                ...($pending ? ['pending' => array_keys(array_filter($scans, self::pending(...)))] : []),
                'at' => now()->toIso8601String(),
            ]);
        }
    }

    /**
     * Searches that wait for the owner: work the evidence does not show, and specialist titles the
     * listing is not categorized under. Neither is dropped as irrelevant.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function unconfirmed(array $rows, array $evidence): array
    {
        $unsure = array_column(array_filter((array) ($evidence['discovery'] ?? []), fn (array $d): bool => ! $d['confirmed']), 'keyword');
        $info = (array) data_get($evidence, 'info.items.0.items.0', []);
        // Delivery the listing itself announces is not waiting for confirmation.
        $published = (string) ($info['description'] ?? '');
        if (preg_match('/\b(we deliver|delivery)\b/i', $published) === 1) {
            $unsure = array_filter($unsure, fn (string $keyword): bool => preg_match('/deliver/i', $keyword) !== 1
                || (preg_match('/same.day/i', $keyword) === 1 && preg_match('/same.day/i', $published) !== 1));
        }
        $listed = array_values(array_filter(array_map(strval(...), [(string) ($info['category'] ?? ''), ...(array) ($info['additional_categories'] ?? [])])));
        $categories = mb_strtolower(implode(' ', $listed));
        $city = self::stems((string) data_get($evidence, 'demand.city'));
        $meaning = function (string $keyword) use ($city): string {
            $words = array_values(array_diff(self::stems($keyword), $city));
            sort($words);

            return implode(' ', $words);
        };
        // Wordings of one search are judged alike, and a search naming a listed category is the business's own.
        $own = array_flip(array_map(fn (array $row): string => $meaning($row['keyword']), array_filter($rows, fn (array $row): bool => $row['group'] === 'customer')));
        $rows = array_map(function (array $row) use ($own, $listed, $meaning, $unsure): array {
            $key = $meaning($row['keyword']);
            $category = $key !== '' && array_filter($listed, fn (string $name): bool => array_diff(explode(' ', $key), self::stems($name)) === []) !== [];

            return in_array($row['group'], ['confirm', 'excluded'], true) && ($category || (isset($own[$key]) && ! in_array($row['keyword'], $unsure, true)))
                ? [...$row, 'group' => 'customer', 'category_search' => $category] : [...$row, 'category_search' => $category];
        }, $rows);

        // Job seekers, and people looking for a shipping counter, are not this business's customers.
        $rows = array_filter($rows, fn (array $row): bool => ! self::notCustomer($row['keyword']) && ! self::offTrade($row['keyword'], $categories));

        $discovered = array_column((array) ($evidence['discovery'] ?? []), 'keyword');

        return array_values(array_map(function (array $row) use ($unsure, $categories, $discovered): array {
            // A search proposed from this business's own evidence is not dropped as irrelevant: the owner decides.
            if ($row['group'] === 'excluded' && in_array($row['keyword'], $discovered, true)
                && (new SearchRelevance)->classify($row['keyword'], [$row['keyword']])['intent'] !== 'informational') {
                $row['group'] = 'confirm';
            }
            $specialist = preg_match('/(endodont|periodont|orthodont|prosthodont|oral surg|pediatric dent)/i', $row['keyword'], $m) === 1
                && $categories !== '' && ! str_contains($categories, mb_strtolower($m[1]));
            // A handyman listing does not show a licensed trade.
            foreach (['plumb', 'electric', 'hvac|heating|air condition'] as $licensed) {
                $specialist = $specialist || (str_contains($categories, 'handyman') && preg_match("/{$licensed}/i", $row['keyword']) === 1 && preg_match("/{$licensed}/i", $categories) !== 1);
            }
            $waits = $specialist || (! ($row['category_search'] ?? false) && in_array($row['keyword'], $unsure, true)
                && ($row['group'] === 'customer' || ($row['group'] === 'excluded' && ($row['need'] ?? '') !== 'comparing prices')));

            return $waits && in_array($row['group'], ['customer', 'excluded'], true) ? [...$row, 'group' => 'confirm'] : $row;
        }, $rows));
    }

    /** Job seekers, and people looking for a shipping counter. */
    public static function notCustomer(string $keyword): bool
    {
        return preg_match('/^shipping\b|\b(hygienist|jobs?|hiring|careers?)\b/i', $keyword) === 1;
    }

    /**
     * A search that reads as another trade: a pet clinic's service searched without any word for
     * animals finds human dentists, and a garage's "ac installation" finds home heating firms.
     */
    public static function offTrade(string $keyword, string $categories): bool
    {
        // Names no product or service at all.
        if (preg_match('/^online ordering( near me)?$/i', $keyword) === 1) {
            return true;
        }
        if (preg_match('/veterinar|animal hospital/i', $categories) === 1) {
            return preg_match('/\b(gum|dental|dentist|teeth|tooth|doctor|surgery|urgent care|vaccinations?)\b/i', $keyword) === 1
                && preg_match('/\b(pets?|dogs?|cats?|animals?|vets?|veterinar\w*|pupp\w*|kittens?)\b/i', $keyword) !== 1;
        }
        if (preg_match('/\bauto\b|automotive|\bcar\b|transmission|mechanic/i', $categories) === 1) {
            return preg_match('/\ba ?c\b|air condition|\bheating\b/i', $keyword) === 1
                && preg_match('/\b(cars?|auto|automotive|vehicles?|trucks?)\b/i', $keyword) !== 1;
        }

        return false;
    }

    /**
     * Held evidence as it is assessed: searches of another trade stay on record and are not used.
     *
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    public static function inTrade(array $evidence): array
    {
        $info = (array) data_get($evidence, 'info.items.0.items.0', []);
        $categories = implode(' ', array_map(strval(...), [(string) ($info['category'] ?? ''), ...(array) ($info['additional_categories'] ?? [])]));
        $keep = fn (mixed $keyword): bool => ! self::offTrade((string) $keyword, $categories);
        $rows = fn (array $list): array => array_values(array_filter($list, fn (mixed $row): bool => $keep(data_get($row, 'keyword'))));
        foreach (['scans', 'scans_wider'] as $key) {
            if (isset($evidence[$key])) {
                $evidence[$key] = array_filter($evidence[$key], fn (string $keyword): bool => $keep($keyword), ARRAY_FILTER_USE_KEY);
            }
        }
        if (isset($evidence['demand']['items'])) {
            $evidence['demand']['items'] = $rows($evidence['demand']['items']);
        }
        if (isset($evidence['discovery'])) {
            $evidence['discovery'] = $rows($evidence['discovery']);
        }
        foreach ((array) ($evidence['intent'] ?? []) as $group => $list) {
            if (is_array($list) && array_is_list($list)) {
                $evidence['intent'][$group] = array_values(array_filter($list, fn (mixed $row): bool => ! is_array($row) || $keep($row['keyword'] ?? '')));
            }
        }

        return $evidence;
    }

    /**
     * One search per intent, so that wordings of the same thing do not crowd out the business's
     * services. The general "find me one" search is measured once, then work the business names
     * itself after, then the rest in the order given.
     *
     * @param  array<int, array{keyword: string, group?: string}>  $rows  in order of preference
     * @return array<int, string>
     */
    public static function distinctIntents(array $rows, string $category, int $limit, string $city = '', string $name = ''): array
    {
        $stems = self::stems(...);
        $general = $stems($category);
        $place = [...$stems($city), 'al', 'ak', 'az', 'ar', 'ca', 'co', 'ct', 'de', 'fl', 'ga', 'hi', 'id', 'il', 'ia', 'ks', 'ky', 'la', 'me', 'md', 'ma', 'mi', 'mn', 'ms', 'mo', 'mt', 'ne', 'nv', 'nh', 'nj', 'nm', 'ny', 'nc', 'nd', 'oh', 'ok', 'or', 'pa', 'ri', 'sc', 'sd', 'tn', 'tx', 'ut', 'vt', 'va', 'wa', 'wv', 'wi', 'wy'];
        $named = array_diff($stems($name), $general, $place);
        $chosen = $specialty = [];
        foreach ($rows as $row) {
            $words = array_values(array_diff($stems($row['keyword']), $place));
            sort($words);
            $intent = array_diff($words, $general) === [] ? '*' : implode(' ', $words);
            if (! isset($chosen[$intent])) {
                $chosen[$intent] = $row['keyword'];
                $specialty[$intent] = $intent !== '*' && ($row['group'] ?? 'customer') === 'customer' && array_intersect($words, $named) !== [];
            }
        }
        $first = isset($chosen['*']) ? ['*' => $chosen['*']] : [];
        $first += array_filter($chosen, fn (string $intent): bool => $specialty[$intent], ARRAY_FILTER_USE_KEY);

        return array_slice(array_values($first + $chosen), 0, $limit);
    }

    /** @return array<int, string>  the meaningful words of a search, with one stem for one thing */
    public static function stems(string $text): array
    {
        $text = (string) preg_replace('/\bplaces? to stay\b/', 'hotel', mb_strtolower($text));

        return array_values(array_unique(array_map(
            fn (string $word): string => mb_substr(['auto' => 'car', 'automotive' => 'car', 'bbq' => 'barbecue', 'barbeque' => 'barbecue', 'lodging' => 'hotel', 'accommodation' => 'hotel', 'accommodations' => 'hotel'][$word] ?? $word, 0, 4),
            array_diff(preg_split('/[^\pL\pN]+/u', $text, -1, PREG_SPLIT_NO_EMPTY), ['near', 'me', 'nearest', 'to', 'in', 'a', 'the', 'my', 'best', 'local', 'find', 'pro', 'professional', 'service', 'services', 'work', 'company']),
        )));
    }

    /**
     * Places that could not be checked are not places where the business is missing.
     *
     * @return array<string, mixed>
     */
    public static function measuredOnly(array $evidence): array
    {
        $evidence['scans'] = array_filter($evidence['scans'] ?? [], self::measured(...));
        if ($evidence['scans'] === [] && ! isset($evidence['scans_unavailable'])) {
            throw new RuntimeException('No search could be measured on the map.');
        }

        return $evidence;
    }

    /** @param  array{points?: array<int, array{error?: string}>}  $scan */
    public static function pending(array $scan): bool
    {
        return in_array('pending_at_provider', array_column($scan['points'] ?? [], 'error'), true);
    }

    /** @param  array{points?: array<int, array{status?: string}>}  $scan */
    public static function measured(array $scan): bool
    {
        $points = $scan['points'] ?? [];

        return $points !== [] && self::failedPoints($scan) * 20 <= count($points);
    }

    /** @param  array{points?: array<int, array{status?: string}>}  $scan */
    public static function failedPoints(array $scan): int
    {
        return count(array_filter($scan['points'] ?? [], fn (array $point): bool => ($point['status'] ?? null) === 'provider_failure'));
    }

    public static function city(string $address): ?string
    {
        $address = trim((string) $address);
        if ($address === '') {
            return null;
        }

        if (preg_match('/(?:^|,)\s*([^,\d][^,]*),\s*[A-Z]{2}(?:\s+\d{5}(?:-\d{4})?)?(?:,\s*(?:US|USA|United States))?\s*$/u', $address, $m) === 1) {
            return trim($m[1]);
        }

        $segments = array_values(array_filter(array_map('trim', explode(',', $address))));
        while (count($segments) > 1 && preg_match('/^(?:US|USA|United States|UK|United Kingdom|RO|Romania|ES|Spain|DE|Germany|FR|France|IT|Italy|PT|Portugal|NL|Netherlands|PL|Poland)$/iu', (string) end($segments)) === 1) {
            array_pop($segments);
        }

        if (count($segments) === 1 && preg_match('/^\s*\d{3,10}(?:-\d+)?\s+\pL/u', (string) $segments[0]) !== 1) {
            return null;
        }

        $city = trim((string) (end($segments) ?: ''));
        $city = trim((string) preg_replace('/^\s*\d{3,10}(?:-\d+)?\s+/u', ' ', $city));
        if ($city !== '' && preg_match('/\pL/u', $city) === 1 && preg_match('/^[\pL\s.\'-]+$/u', $city) === 1) {
            return $city;
        }

        return null;
    }

    /** The state's full name, so that a town is not priced in another state's town of the same name. */
    public static function state(string $address): ?string
    {
        if (preg_match('/,\s*([A-Z]{2})(?:\s+\d{5}(?:-\d{4})?)?(?:,\s*(?:US|USA|United States))?\s*$/u', trim($address), $m) !== 1) {
            return null;
        }

        return array_combine(explode(' ', 'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY'),
            explode(',', 'Alabama,Alaska,Arizona,Arkansas,California,Colorado,Connecticut,Delaware,District of Columbia,Florida,Georgia,Hawaii,Idaho,Illinois,Indiana,Iowa,Kansas,Kentucky,Louisiana,Maine,Maryland,Massachusetts,Michigan,Minnesota,Mississippi,Missouri,Montana,Nebraska,Nevada,New Hampshire,New Jersey,New Mexico,New York,North Carolina,North Dakota,Ohio,Oklahoma,Oregon,Pennsylvania,Rhode Island,South Carolina,South Dakota,Tennessee,Texas,Utah,Vermont,Virginia,Washington,West Virginia,Wisconsin,Wyoming'))[$m[1]] ?? null;
    }

    private function buy(ProspectReport $report, string $step, float $estimate, bool $internal, \Closure $call): array
    {
        $reference = "growth:{$report->uuid}:{$step}:".now()->format('YmdHis');
        if ($estimate <= 0) {
            return $call();
        }
        $this->budgets->reserve($estimate, $reference, internalValidation: $internal);
        try {
            $response = $call();
        } catch (Throwable $exception) {
            // A failed call is charged at its estimate rather than left reserved for good.
            $unsent = $exception instanceof ProfileOptimizationException && in_array($exception->category, PurchaseLedger::NOT_SENT, true);
            $this->budgets->settle($reference, $unsent ? 0.0 : $estimate);

            throw $exception;
        }
        $this->budgets->settle($reference, $response['cost_usd'] ?? $estimate);

        return $response;
    }

    /** Read-only page observations; a business without a reachable website has none. */
    private function website(ProspectReport $report, string $url): array
    {
        $user = (string) config('growth_report.browser_user');
        if ($url === '' || ($user === '' && function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            return [];
        }
        // The page being read is untrusted: no worker environment, and no root.
        $directory = (string) (config('growth_report.browser_dir') ?: base_path());
        $command = [config('growth_report.node'), $directory.'/scripts/collect-website-observations.mjs', '-', '-'];
        $environment = array_filter(['PATH='.getenv('PATH'), 'HOME=/tmp', config('growth_report.chromium') ? 'CHROMIUM='.config('growth_report.chromium') : null]);
        $identity = $user === '' ? [] : ['setpriv', '--reuid='.$user, '--regid=nogroup', '--clear-groups'];
        $result = Process::path($directory)->timeout(120)->input(json_encode([['type' => 'report', 'url' => $url]]))->run([...$identity, 'env', '-i', ...$environment, ...$command]);

        if (! $result->successful()) {
            throw new RuntimeException('The website reader failed: '.mb_substr($result->errorOutput(), 0, 400));
        }

        return (array) (json_decode($result->output(), true)['report'] ?? []);
    }
}
