<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProspectReport;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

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
            'cid' => (string) data_get($snapshot, 'report.cid', ''),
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
        // Competitors observed by the API-first discovery are shown as soon as they are held,
        // before any ranking scan completes. A later scan only adds measured visibility.
        $competitors = $this->competitors((array) ($evidence['competitor_evidence'] ?? []));

        return [
            'observed_at' => (string) data_get($snapshot, 'result.assessed_at'),
            'profile_at' => data_get($snapshot, 'collected.info.collected_at'),
            'demand_at' => data_get($snapshot, 'demand_meta.collected_at'),
            'city' => (string) data_get($snapshot, 'demand_meta.city', ''),
            'country' => (string) data_get($snapshot, 'demand_meta.country', ''),
            'language' => (string) data_get($snapshot, 'demand_meta.language', ''),
            'business' => [
                'name' => (string) data_get($snapshot, 'report.name'),
                'place_id' => $own,
                'cid' => (string) data_get($snapshot, 'report.cid', ''),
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
            'competitors' => $competitors,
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
     * The same observation built from retained evidence when the report presentation never
     * finished. Every field the customer screens read comes from evidence already held, so a
     * failed report build never hides profile facts, keywords, competitors or maps tasks.
     *
     * @param  array<string, mixed>  $evidence  the retained evidence behind the unfinished report
     * @return array<string, mixed>
     */
    public function fromEvidence(ProspectReport $report, array $evidence): array
    {
        $facts = app(ProfileScoreEvidence::class)->factsFromReport($report);
        $info = (array) data_get($evidence, 'info.items.0.items.0', []);
        $demand = (array) data_get($evidence, 'demand', []);
        $city = (string) ($demand['city'] ?? data_get($info, 'address_info.city') ?? $report->search?->city ?? '');
        $country = (string) ($demand['country'] ?? data_get($info, 'address_info.country_code') ?? '');
        $language = (string) ($demand['language'] ?? '');
        $own = (string) ($report->place_id ?? '');
        $website = (string) ($facts['website'] ?? data_get($info, 'url', ''));
        $directCategories = array_values(array_unique(array_filter([
            (string) ($facts['category'] ?? ''),
            ...array_map(strval(...), (array) ($facts['additional_categories'] ?? [])),
            (string) data_get($info, 'category', ''),
            ...array_map(strval(...), (array) data_get($info, 'additional_categories', [])),
        ], fn (string $category): bool => $category !== '')));
        $mine = [
            'place_id' => $own,
            'cid' => (string) ($report->cid ?? ''),
            'host' => $this->host($website),
            'names' => array_values(array_filter(array_map(mb_strtolower(...), [
                (string) ($facts['name'] ?? $report->business_name),
                (string) $report->business_name,
            ]))),
        ];
        $ranking = [];
        foreach ((array) data_get($evidence, 'scans', []) as $keyword => $scan) {
            if (is_array($scan)) {
                $ranking[$keyword] = $this->scan($scan, $directCategories, $mine);
            }
        }
        $demandRows = array_values(array_map(fn (array $item): array => [
            'keyword' => (string) $item['keyword'],
            'volume' => is_numeric($item['search_volume'] ?? null) ? (int) $item['search_volume'] : null,
            'group' => 'confirm',
            'found' => null,
            'top3' => null,
            'total' => null,
            'trend' => null,
            'need' => null,
        ], array_values(array_filter((array) ($demand['items'] ?? []), fn (array $item): bool => filled($item['keyword'] ?? null)))));

        // Reuses the normal intent-and-evidence pool so the evidence-only path never invents a
        // second discovery contract. Measured demand rows join as unconfirmed evidence.
        $searchPool = collect($this->searchPool([], $evidence, []))->keyBy('keyword');
        foreach ($demandRows as $row) {
            if (! $searchPool->has($row['keyword'])) {
                $searchPool[$row['keyword']] = [
                    'keyword' => $row['keyword'],
                    'volume' => $row['volume'],
                    'confirmed' => false,
                    'source' => 'evidence',
                ];
            }
        }
        $searchPool = $searchPool->values()->all();
        // A run with no usable volume is an attempt, not a measurement. Only a numeric figure
        // advances demand freshness; an empty or unavailable answer never looks current.
        $measuredDemand = collect((array) ($demand['items'] ?? []))->contains(fn (array $item): bool => is_numeric($item['search_volume'] ?? null));
        $demandAt = $measuredDemand ? data_get($demand, 'collected_at') : null;

        return [
            'observed_at' => (string) ($demandAt ?? data_get($evidence, 'info.collected_at') ?? now()->toIso8601String()),
            'profile_at' => data_get($evidence, 'info.collected_at'),
            'demand_at' => $demandAt,
            'city' => $city,
            'country' => $country,
            'language' => $language,
            'business' => [
                'name' => (string) ($facts['name'] ?? $report->business_name),
                'place_id' => $own,
                'cid' => (string) ($report->cid ?? data_get($info, 'cid', '')),
                'categories' => array_values(array_filter([
                    (string) ($facts['category'] ?? ''),
                    ...array_map(strval(...), (array) ($facts['additional_categories'] ?? [])),
                ])),
                'rating' => $facts['rating'] ?? null,
                'reviews' => $facts['review_count'] ?? null,
                'website' => $website,
                'vertical' => app(ProfileAssessment::class)->vertical((string) ($facts['category'] ?? '')),
                'host' => $mine['host'],
                'own_names' => $mine['names'],
                'direct_categories' => $directCategories,
                'customers' => 'customers',
                'operating' => [],
            ],
            'demand' => $demandRows,
            'baseline_keywords' => array_values(array_unique(array_filter([
                ...array_column($demandRows, 'keyword'),
                ...array_keys($ranking),
                ...array_column($searchPool, 'keyword'),
            ], fn (mixed $keyword): bool => is_string($keyword) && $keyword !== ''))),
            'history' => [],
            'ranking' => $ranking,
            'competitors' => $this->competitors((array) data_get($evidence, 'competitor_evidence', [])),
            'search_pool' => $searchPool,
            'review_topics' => array_slice(array_keys((array) data_get($info, 'place_topics', [])), 0, 10),
            'own_hours' => data_get($info, 'work_time.work_hours.timetable'),
            'own_posts' => count((array) data_get($evidence, 'posts.items.0.items', [])),
            'posts_observed' => data_get($evidence, 'posts.collected_at') !== null,
            'recurring_complaints' => 0,
            'unavailable' => array_values(array_filter((array) ($demand['failed'] ?? []))),
            'website_services' => [],
            'listed_services' => array_values(array_filter(array_column((array) ($info['services'] ?? []), 'title'))),
            'priorities' => [],
            'prepared' => ['description' => [], 'posts' => [], 'actions' => []],
        ];
    }

    /**
     * Provider-observed comparable businesses as profiles, without map visibility. Fields are
     * kept null when they were never observed; the source records when and from where.
     *
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<string, array<string, mixed>>
     */
    private function competitors(array $evidence): array
    {
        $profiles = [];
        foreach ($evidence as $row) {
            $id = (string) ($row['place_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $categories = array_values(array_filter(array_map('strval', (array) ($row['categories'] ?? []))));
            if ($categories === [] && filled($row['category'] ?? null)) {
                $categories = [(string) $row['category']];
            }
            $categoryIds = array_values(array_filter(array_map('strval', (array) ($row['category_ids'] ?? []))));
            $services = array_values(array_filter(array_map('strval', (array) ($row['services'] ?? []))));
            $sources = [];
            if ($categories !== []) {
                $sources['categories'] = ['at' => null, 'source' => 'provider'];
            }
            if ($categoryIds !== []) {
                $sources['category_ids'] = ['at' => null, 'source' => 'provider'];
            }
            if ($services !== []) {
                $sources['services'] = ['at' => null, 'source' => 'provider'];
            }
            $profiles[$id] = [
                'place_id' => $id,
                'name' => (string) ($row['name'] ?? ''),
                'cid' => $row['cid'] ?? null,
                'website' => $row['website'] ?? null,
                'categories' => $categories,
                'category_ids' => $categoryIds === [] ? null : $categoryIds,
                'services' => $services,
                'products' => null,
                'hours' => null,
                'posts' => null,
                'website_info' => null,
                'rating' => isset($row['rating']) && is_numeric($row['rating']) ? (float) $row['rating'] : null,
                'reviews' => isset($row['reviews']) && is_numeric($row['reviews']) ? (int) $row['reviews'] : null,
                'visibility' => [],
                'sources' => $sources,
            ];
        }

        return $profiles;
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
                // "The intent review accepted it" is evidence the phrase is a
                // customer search, not evidence the business already offers the
                // work. Only first-party offering evidence may confirm it.
                $add($keyword, $volumes->get($keyword), false, 'evidence');
            }
        }
        // API and competitor discoveries join the pool as unconfirmed ideas, so keyword research
        // shows what was found even before demand or ranking are available.
        foreach ((array) ($evidence['discovery'] ?? []) as $row) {
            $keyword = (string) ($row['keyword'] ?? '');
            $source = (string) ($row['source'] ?? '');
            // Legacy discovery rows without provenance were generated by the old English fallback.
            // They are kept as research material, never as owner/Google-confirmed offerings.
            $source = $source === '' ? 'legacy_ai' : $source;
            $confirmed = in_array($source, ['listed_service', 'owner_confirmed', 'google_terms'], true)
                && (bool) ($row['confirmed'] ?? false);
            $add($keyword, $volumes->get($keyword), $confirmed, $source);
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
                || (filled($mine['cid'] ?? null) && ($c['cid'] ?? null) !== null && hash_equals((string) $mine['cid'], (string) $c['cid']))
                || $mine['host'] !== null && $this->host($c['website'] ?? null) === $mine['host']
                || in_array(mb_strtolower((string) ($c['name'] ?? '')), $mine['names'], true))
            ->sortByDesc(fn (array $c): array => [(int) ($c['top_three_cells'] ?? 0), (int) ($c['review_count'] ?? 0)])
            ->map(fn (array $c): array => [
                ...Arr::only($c, ['place_id', 'name', 'cid', 'category', 'additional_categories', 'category_ids', 'rating', 'review_count', 'website', 'domain', 'address', 'latitude', 'longitude']),
                'top3' => (int) ($c['top_three_cells'] ?? 0),
                'top10' => (int) ($c['top_ten_cells'] ?? 0),
                'points' => (int) ($c['top_ten_cells'] ?? 0),
                // Only a comparable business is a competitor; a nearby one of another trade is not.
                // The distinction is preserved, not used to delete the observation: a business
                // discovered in the surrounding market is still shown as "seen in results", while
                // only a comparable business counts as a competitor.
                'direct' => $this->isDirectCompetitor($c, $directCategories),
                'comparable' => $this->isDirectCompetitor($c, $directCategories),
            ])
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

    /**
     * A competitor belongs to the business's own trade when one of its categories matches one of
     * the business's categories. Labels are compared after case and diacritic folding, and
     * canonical `gcid:` identities are compared by their slug so a localized provider label is
     * never mistaken for another trade.
     *
     * @param  array<string, mixed>  $competitor
     * @param  array<int, string>  $direct
     */
    private function isDirectCompetitor(array $competitor, array $direct): bool
    {
        $their = $this->categoryTokens([
            $competitor['category'] ?? null,
            ...(array) ($competitor['additional_categories'] ?? []),
            ...(array) ($competitor['category_ids'] ?? []),
        ]);
        $ours = $this->categoryTokens($direct);

        return $their !== [] && array_intersect($their, $ours) !== [];
    }

    /**
     * @param  array<int, mixed>  $categories
     * @return array<int, string>
     */
    private function categoryTokens(array $categories): array
    {
        $tokens = [];
        foreach ($categories as $category) {
            $value = trim((string) $category);
            if ($value === '') {
                continue;
            }
            $folded = mb_strtolower(Str::ascii($value));
            $tokens[] = $folded;
            if (preg_match('/gcid:([a-z0-9_]+)/i', $folded, $matches) === 1) {
                $tokens[] = $matches[1];
            } elseif (str_contains($value, ':')) {
                $tokens[] = mb_strtolower(Str::ascii(trim(substr($value, (int) strrpos($value, ':') + 1))));
            }
        }

        return array_values(array_unique(array_filter($tokens)));
    }
}
