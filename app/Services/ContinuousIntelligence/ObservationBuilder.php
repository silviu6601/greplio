<?php

namespace App\Services\ContinuousIntelligence;

use Illuminate\Support\Arr;

/**
 * The compact, self-contained record of what was known about a business at one moment.
 * It is kept with the manager cycle, so later checks can be compared after report access ends.
 */
class ObservationBuilder
{
    /**
     * @param  array<string, mixed>  $snapshot  the retained Business Growth Report snapshot (read only)
     * @param  array<string, mixed>  $evidence  the retained evidence behind it (read only)
     * @return array<string, mixed>
     */
    public function fromReport(array $snapshot, array $evidence): array
    {
        $context = (array) data_get($snapshot, 'result.context', []);
        $demand = array_map(
            fn (array $row): array => Arr::only($row, ['keyword', 'volume', 'group', 'found', 'top3', 'total', 'trend', 'need']),
            (array) ($snapshot['demand'] ?? []),
        );
        $wanted = array_flip(array_column($demand, 'keyword'));
        $history = [];

        foreach ((array) data_get($evidence, 'demand.items', []) as $item) {
            if (isset($wanted[$item['keyword']]) && ! empty($item['monthly_searches'])) {
                $history[$item['keyword']] = array_values((array) $item['monthly_searches']);
            }
        }

        $direct = (array) ($snapshot['direct_categories'] ?? []);
        $own = (string) data_get($snapshot, 'report.place_id');
        $ranking = [];
        // Twin and related listings of the same business are never its competitors.
        $mine = [
            'place_id' => $own,
            'host' => $this->host(data_get($snapshot, 'report.website')),
            'names' => array_map(mb_strtolower(...), array_values(array_filter([data_get($snapshot, 'report.name'), data_get($snapshot, 'report.listed_name'),
                ...array_column((array) data_get($snapshot, 'result.related_listings', []), 'name')]))),
        ];

        foreach ((array) ($snapshot['scans'] ?? []) as $keyword => $scan) {
            $ranking[$keyword] = $this->scan($scan, $direct, $mine);
        }

        $prepared = fn (string $task): array => array_values(array_map(
            fn (array $item): array => Arr::only($item, ['title', 'text', 'owner_confirmation']),
            (array) data_get($snapshot, "ai.{$task}.items", []),
        ));

        return [
            'observed_at' => (string) data_get($snapshot, 'result.assessed_at'),
            'profile_at' => data_get($snapshot, 'collected.info.collected_at'),
            'demand_at' => data_get($snapshot, 'demand_meta.collected_at'),
            'city' => (string) data_get($snapshot, 'demand_meta.city', ''),
            'country' => (string) data_get($snapshot, 'demand_meta.country', 'United States'),
            'language' => (string) data_get($snapshot, 'demand_meta.language', 'en'),
            'business' => [
                'name' => (string) data_get($snapshot, 'report.name'),
                'place_id' => $own,
                'categories' => array_values((array) ($snapshot['own_categories'] ?? [])),
                'rating' => data_get($snapshot, 'report.rating'),
                'reviews' => data_get($snapshot, 'report.reviews'),
                'website' => data_get($snapshot, 'report.website'),
                'vertical' => data_get($snapshot, 'result.business.vertical'),
                'host' => $mine['host'],
                'own_names' => $mine['names'],
                'direct_categories' => array_values($direct),
                'customers' => (string) data_get($snapshot, 'terms.customers', 'customers'),
                'operating' => Arr::only((array) data_get($snapshot, 'result.operating', []), ['eligible', 'state', 'note']),
            ],
            'demand' => $demand,
            // Report measurements are the trusted baseline: a later, unrelated
            // observation must never delete them, and relevance pruning keeps them.
            'baseline_keywords' => array_values(array_unique(array_filter([
                ...array_column($demand, 'keyword'),
                ...array_keys((array) ($snapshot['scans'] ?? [])),
            ], fn (mixed $keyword): bool => is_string($keyword) && $keyword !== ''))),
            'history' => $history,
            'ranking' => $ranking,
            'search_pool' => $this->searchPool($snapshot, $evidence, $wanted),
            'review_topics' => array_slice(array_keys((array) data_get($evidence, 'info.items.0.items.0.place_topics', [])), 0, 10),
            'own_hours' => data_get($evidence, 'info.items.0.items.0.work_time.work_hours.timetable'),
            'own_posts' => count((array) data_get($evidence, 'posts.items.0.items', [])),
            'posts_observed' => data_get($evidence, 'posts.collected_at') !== null,
            'recurring_complaints' => count((array) data_get($snapshot, 'result.review_intelligence.recurring', [])),
            'unavailable' => array_values((array) ($snapshot['unavailable'] ?? [])),
            'website_services' => array_values((array) ($context['website_services'] ?? [])),
            'listed_services' => array_values(array_filter(array_column((array) data_get($snapshot, 'collected.info.items.0.items.0.services', []), 'title'))),
            'priorities' => array_values(array_map(
                fn (array $row): array => Arr::only($row, ['area', 'improvement', 'needs', 'value']),
                (array) data_get($snapshot, 'result.priorities', []),
            )),
            'prepared' => [
                'description' => $prepared('description'),
                'posts' => $prepared('deliverables'),
                'actions' => $prepared('actions'),
            ],
        ];
    }

    /**
     * Searches the report held but did not show: the raw material for later discovery.
     *
     * @return array<int, array{keyword: string, volume: ?int, confirmed: bool, source: string}>
     */
    private function searchPool(array $snapshot, array $evidence, array $shown): array
    {
        $pool = [];
        $add = function (string $keyword, ?int $volume, bool $confirmed, string $source) use (&$pool, $shown): void {
            if ($keyword !== '' && ! isset($shown[$keyword])) {
                $pool[$keyword] ??= compact('keyword', 'volume', 'confirmed', 'source');
            }
        };
        $volumes = collect((array) data_get($evidence, 'demand.items', []))->pluck('search_volume', 'keyword');

        // Only searches the report's intent review accepted: an unreviewed idea is not this business's search.
        foreach (['acquisition_keywords'] as $list) {
            foreach ((array) data_get($evidence, "intent.{$list}", []) as $row) {
                $keyword = (string) ($row['keyword'] ?? '');
                $add($keyword, $volumes->get($keyword), ! ($row['requires_confirmation'] ?? true), 'evidence');
            }
        }

        return array_values($pool);
    }

    /**
     * @param  array<string, mixed>  $scan
     * @param  array<int, string>  $directCategories
     * @param  array{place_id: string, host: ?string, names: array<int, string>}  $mine
     * @return array<string, mixed>
     */
    public function scan(array $scan, array $directCategories, array $mine): array
    {
        $competitors = collect((array) ($scan['competitors'] ?? []))
            ->reject(fn (array $c): bool => ($c['place_id'] ?? null) === $mine['place_id']
                || $mine['host'] !== null && $this->host($c['website'] ?? null) === $mine['host']
                || in_array(mb_strtolower((string) ($c['name'] ?? '')), $mine['names'], true))
            ->sortByDesc(fn (array $c): array => [(int) ($c['top_three_cells'] ?? 0), (int) ($c['review_count'] ?? 0)])
            ->map(fn (array $c): array => [
                ...Arr::only($c, ['place_id', 'name', 'category', 'category_ids', 'rating', 'review_count', 'website', 'cid']),
                'top3' => (int) ($c['top_three_cells'] ?? 0),
                // Only a comparable business is a competitor; a nearby one of another trade is not.
                'direct' => in_array($c['category'] ?? null, $directCategories, true),
            ])
            ->filter(fn (array $c): bool => $c['direct'])
            ->take(5)
            ->values()
            ->all();

        return [
            ...Arr::only($scan, ['keyword', 'observed_at', 'radius_meters', 'grid', 'configuration']),
            'points' => array_map(
                fn (array $p): array => Arr::only($p, ['lat', 'lng', 'row', 'column', 'position', 'status', 'query']),
                (array) ($scan['points'] ?? []),
            ),
            'competitors' => $competitors,
        ];
    }

    private function host(?string $url): ?string
    {
        $host = parse_url((string) $url, PHP_URL_HOST);

        return is_string($host) ? preg_replace('/^www\./', '', mb_strtolower($host)) : null;
    }
}
