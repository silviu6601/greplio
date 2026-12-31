<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GrowthReport\GrowthReportCollector;
use App\Services\Prospects\GeographicRankingScanService;
use Illuminate\Support\Facades\Context;
use RuntimeException;

/**
 * Paid renewal through the existing client, so the purchase ledger, request fingerprints,
 * queued mode and the spending pause apply. The retained report evidence is never written.
 */
class DataForSeoEvidenceProvider implements EvidenceProvider
{
    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly ObservationBuilder $observations,
        private readonly CompetitorProfiles $profiles,
    ) {}

    public function collect(ProspectReport $report, array $item, array $observation): array
    {
        Context::add('provider_reference', 'intelligence:'.$report->id);
        Context::add('provider_business', $observation['business']['place_id']);
        Context::add('provider_country', (string) ($observation['market']['country'] ?? $observation['country'] ?? ''));
        Context::add('provider_language', (string) ($observation['market']['language'] ?? $observation['language'] ?? ''));
        Context::add('provider_category', (string) data_get($observation, 'business.canonical.primary.canonical_id', ''));
        Context::add('market_source', (string) data_get($observation, 'market.source', ''));
        Context::add('maps_mode', (string) config('growth_report.grid.mode'));
        $now = now()->toIso8601String();
        $country = (string) ($observation['market']['country'] ?? $observation['country'] ?? '');
        $language = (string) ($observation['market']['language'] ?? $observation['language'] ?? '');
        $city = (string) ($observation['market']['locality'] ?? $observation['city'] ?? '');
        if ($country === '' || $language === '') {
            throw new RuntimeException('The research market country and language are required before any paid operation.');
        }

        // Revalidate relevance before any paid keyword or ranking operation: an
        // excluded phrase must never regain eligibility from a historical row.
        if (isset($item['keyword'])) {
            $keyword = (string) $item['keyword'];
            $discovered = collect((array) ($observation['discovered'] ?? []))->firstWhere('keyword', $keyword);
            $source = is_array($discovered) ? ($discovered['source'] ?? null) : null;
            $confirmed = is_array($discovered) && ($discovered['confirmed'] ?? false) === true;
            $baseline = in_array($keyword, (array) ($observation['baseline_keywords'] ?? []), true);
            if (! $baseline && ! $confirmed && ! app(KeywordRelevanceService::class)->relevant($keyword, $observation, is_string($source) ? $source : null)) {
                return $observation;
            }
        }

        if ($item['kind'] === 'new_demand') {
            $keywords = app(KeywordLifecycle::class)->awaitingDemand($observation);
            $found = collect($this->client->keywordSearchVolumeLive($keywords, $city, $country, $language)['items'])->keyBy('keyword');
            foreach ((array) ($observation['discovered'] ?? []) as $i => $row) {
                if (in_array($row['keyword'], $keywords, true)) {
                    $observation['discovered'][$i] = [...$row, 'volume' => data_get($found->get($row['keyword']), 'search_volume'), 'demand_checked_at' => $now];
                }
            }
            // A report search the owner has since confirmed is held with the demand rows.
            foreach ($observation['demand'] as $i => $row) {
                if (in_array($row['keyword'], $keywords, true)) {
                    $observation['demand'][$i] = [...$row, 'volume' => data_get($found->get($row['keyword']), 'search_volume'), 'demand_checked_at' => $now];
                }
            }
            $observation['discovered_demand_at'] = $now;

            return $observation;
        }

        if (in_array($item['kind'], ['ranking', 'new_ranking'], true)) {
            $new = $item['kind'] === 'new_ranking';
            // A new search takes the centre and area of the first measurement held, on a small grid.
            $held = $new ? collect($observation['ranking'])->first(fn (array $scan): bool => isset($scan['configuration']['latitude'])) : $observation['ranking'][$item['keyword']];
            $new && $held['grid'] = ['columns' => 3, 'rows' => 3];
            $configuration = $held['configuration'];
            // The same centre, area and grid as before, so the two measurements can be compared.
            $scan = app(GeographicRankingScanService::class)->scan($item['keyword'], (string) $report->address,
                [(float) $configuration['latitude'], (float) $configuration['longitude']], (array) $report->business_snapshot,
                (string) $configuration['language'], (int) $held['radius_meters'],
                reference: "intelligence:{$report->uuid}:".md5($item['keyword']).':'.now()->format('Ymd'), country: (string) $configuration['country'],
                gridColumns: (int) $held['grid']['columns'], gridRows: (int) $held['grid']['rows']);

            if (GrowthReportCollector::pending($scan) || ! GrowthReportCollector::measured($scan)) {
                throw new RuntimeException('The measurement is not complete yet.');
            }
            $fresh = $this->observations->scan($scan, $observation['business']['direct_categories'],
                ['place_id' => $observation['business']['place_id'], 'host' => $observation['business']['host'], 'names' => $observation['business']['own_names']]);
            $observation['ranking'][$item['keyword']] = [...$fresh, 'observed_at' => $now];

            return $new ? $this->track($observation, $item['keyword'], $now) : $observation;
        }

        if ($item['kind'] === 'demand') {
            $items = collect($this->client->keywordSearchVolumeLive(array_values(array_unique([...array_column($observation['demand'], 'keyword'), ...array_column((array) ($observation['discovered'] ?? []), 'keyword')])), $city, $country, $language)['items'])->keyBy('keyword');

            foreach ($observation['demand'] as $i => $row) {
                $fresh = $items->get($row['keyword']);
                $observation['demand'][$i]['demand_checked_at'] = $now;
                if ($fresh !== null) {
                    $observation['demand'][$i]['volume'] = $fresh['search_volume'];
                    $observation['history'][$row['keyword']] = $fresh['monthly_searches'] ?? [];
                }
            }
            foreach ((array) ($observation['discovered'] ?? []) as $i => $row) {
                $observation['discovered'][$i]['demand_checked_at'] = $now;
                if ($fresh = $items->get($row['keyword'])) {
                    $observation['discovered'][$i]['volume'] = $fresh['search_volume'];
                }
            }
            $observation['demand_at'] = $now;

            return $observation;
        }

        if (in_array($item['kind'], ['competitor_listing', 'competitor_posts'], true)) {
            $competitor = $observation['competitors'][$item['place_id']];
            if ($item['kind'] === 'competitor_posts') {
                $answer = $this->client->googleMyBusinessUpdatesLive($city, $item['place_id'], $competitor['cid'], $language);
                $competitor = $this->profiles->fromPosts($competitor, (array) data_get($answer, 'items.0.items', []));
            } else {
                $info = (array) data_get($this->client->businessInfoByIdentityLive($city, $item['place_id'], $competitor['cid'], $language), 'items.0.items.0', []);
                if ($info === []) {
                    throw new RuntimeException('The competitor listing could not be read.');
                }
                $competitor = $this->profiles->fromListing($competitor, $info);
            }
            $observation['competitors'][$item['place_id']] = $competitor;

            return $observation;
        }

        $info = (array) data_get($this->client->businessInfoByIdentityLive($city, $report->place_id, $report->cid, $language), 'items.0.items.0', []);
        if ($info === []) {
            throw new RuntimeException('The business listing could not be read.');
        }
        $observation['business']['rating'] = data_get($info, 'rating.value', $observation['business']['rating']);
        $observation['business']['reviews'] = data_get($info, 'rating.votes_count', $observation['business']['reviews']);
        // Only what the answer holds is taken; an absent field keeps what was known.
        if ($services = array_values(array_filter(array_column((array) ($info['services'] ?? []), 'title')))) {
            $observation['listed_services'] = $services;
        }
        if ($hours = data_get($info, 'work_time.work_hours.timetable')) {
            $observation['own_hours'] = $hours;
        }
        $observation['profile_at'] = $now;

        return $observation;
    }

    /** A measured new search joins the tracked ones, so it is compared, prioritized and renewed like them. */
    private function track(array $observation, string $keyword, string $now): array
    {
        $found = collect((array) ($observation['discovered'] ?? []))->firstWhere('keyword', $keyword);
        $demand = collect($observation['demand'])->keyBy('keyword');
        $demand[$keyword] = [...(array) $demand->get($keyword, ['keyword' => $keyword, 'volume' => $found['volume'] ?? null]), 'group' => 'customer'];
        $observation['demand'] = $demand->values()->all();

        foreach ((array) ($observation['discovered'] ?? []) as $i => $row) {
            if ($row['keyword'] === $keyword) {
                $observation['discovered'][$i]['measured_at'] = $now;
            }
        }

        return $observation;
    }
}
