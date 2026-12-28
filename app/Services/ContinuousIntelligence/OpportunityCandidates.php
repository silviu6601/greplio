<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\BusinessManager\ServiceIdentity;
use App\Services\Prospects\GrowthOpportunityEngine as Engine;
use App\Services\Prospects\QueryTaxonomy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Deterministic opportunity candidates from one observation. The Growth Opportunity Engine decides
 * eligibility, score, priority and confidence; this only states what the evidence shows.
 */
class OpportunityCandidates
{
    public function __construct(private readonly QueryTaxonomy $taxonomy) {}

    /**
     * @param  array<string, mixed>  $observation
     * @return array<int, array<string, mixed>>
     */
    public function from(array $observation): array
    {
        $business = $observation['business'];

        // Growth work is never recommended for a business that may not be operating.
        if (($business['operating']['eligible'] ?? true) === false) {
            return [$this->candidate(Engine::TYPE_INCONSISTENCY, 'operating-status', 'Confirm the business is still operating', [
                'summary' => (string) ($business['operating']['note'] ?: 'Public evidence leaves the operating status unconfirmed.'),
                'why_it_matters' => 'Growth work is on hold until you confirm the business is open and taking customers.',
                'recommended_improvement' => 'Confirm the current status before anything else is prepared.',
                'owner_involvement' => 'confirmation',
                'evidence' => ['operating' => $business['operating']],
                'factors' => ['business_relevance' => 100, 'feasibility' => 90],
            ])];
        }

        $offered = [];

        return array_map(function (array $candidate) use (&$offered): array {
            $text = $candidate['future_action']['prepared']['text'] ?? null;

            if ($text !== null && in_array($text, $offered, true)) {
                $candidate['future_action']['prepared'] = null;
            }
            $offered[] = $text;

            return $candidate;
        }, [
            ...$this->searches($observation),
            ...$this->confirmations($observation),
            ...$this->trust($observation),
            ...$this->unmeasured($observation),
            ...$this->trends($observation),
            ...$this->profile($observation),
        ]);
    }

    /** Visibility gaps and strengths for the searches that were measured on the map. */
    private function searches(array $observation): array
    {
        $rows = [];

        foreach ($observation['demand'] as $demand) {
            $keyword = $demand['keyword'];
            $scan = $observation['ranking'][$keyword] ?? null;

            // "confirm" searches are about work the owner has not confirmed; they are asked, not ranked.
            if ($scan === null || $demand['group'] !== 'customer') {
                continue;
            }

            [$found, $top3, $total] = $this->coverage($scan);

            if ($total === 0) {
                continue;
            }

            $share = $top3 / $total;
            $strong = $share >= config('continuous_intelligence.rules.strength_top3_share');
            $rival = $scan['competitors'][0] ?? null;
            $measured = "In the top three at {$top3} of {$total} points checked for \u{201C}{$keyword}\u{201D}".($found === 0 ? '; not found in the results sampled at any of them.' : '.');
            $rivalLine = $rival && $rival['top3'] > $top3
                ? " {$rival['name']} appeared in the top three at {$rival['top3']} of the same points."
                : '';

            $rows[] = $this->candidate($strong ? Engine::TYPE_STRONG_PERFORMER : Engine::TYPE_WEAK_VISIBILITY, 'search:'.$keyword, $strong
                ? "Protect your position for \u{201C}{$keyword}\u{201D}"
                : "Get found for \u{201C}{$keyword}\u{201D}", [
                    'keyword' => $keyword,
                    'volume' => $demand['volume'],
                    'summary' => $measured.($strong ? '' : $rivalLine),
                    'why_it_matters' => $demand['volume'] === null
                        ? 'This is a search your customers use. Its search volume was not measured.'
                        : number_format($demand['volume'])." monthly searches in {$observation['city']}. These are searches, not a count of customers.",
                    'recommended_improvement' => $strong
                        ? 'Keep the profile accurate and keep asking real customers for honest reviews; check this search again next month.'
                        : 'Make sure the profile, description and website clearly state this work, using only what you confirm you offer.',
                    'owner_involvement' => $strong ? 'none' : 'approval',
                    'evidence' => ['keyword' => $keyword, 'volume' => $demand['volume'], 'top3' => $top3, 'found' => $found, 'points' => $total,
                        'measured_at' => $scan['observed_at'] ?? null, 'radius_meters' => $scan['radius_meters'] ?? null, 'competitor' => $rival, 'intent' => $this->intent($keyword)],
                    'prepared' => $strong ? null : $this->preparedFor($observation, $keyword),
                    'factors' => [
                        'business_relevance' => 100,
                        'local_demand' => $this->demandScore($demand['volume']),
                        'commercial_intent' => $this->intentScore($keyword),
                        'visibility_gap' => $strong ? null : (int) round((1 - $share) * 100),
                        'feasibility' => $strong ? 50 : 80,
                    ],
                    'success_measurement' => ['Check the same search from the same points and compare the top-three count.'],
                ]);
        }

        usort($rows, fn (array $a, array $b): int => [$a['type'], -(int) $a['volume']] <=> [$b['type'], -(int) $b['volume']]);
        $limit = config('continuous_intelligence.limits.visibility');

        return [
            ...array_slice(array_values(array_filter($rows, fn (array $r): bool => $r['type'] === Engine::TYPE_WEAK_VISIBILITY)), 0, $limit),
            ...array_slice(array_values(array_filter($rows, fn (array $r): bool => $r['type'] === Engine::TYPE_STRONG_PERFORMER)), 0, $limit),
        ];
    }

    /** Services the evidence suggests but the profile does not confirm: the owner is asked first. */
    private function confirmations(array $observation): array
    {
        $listed = array_map(fn (string $s): string => ServiceIdentity::canonical($s), $observation['listed_services']);
        $categories = array_map(fn (string $s): string => ServiceIdentity::canonical($s), $observation['business']['categories']);
        $rows = [];

        foreach ($observation['website_services'] as $service) {
            $name = (string) $service['name'];
            $rows[$name] = ['name' => $name, 'source' => 'website', 'quote' => $service['quote'] ?? null, 'url' => $service['url'] ?? null,
                'demand' => $this->related($observation, $name)];
        }

        $known = $this->stems(implode(' ', [...$observation['business']['categories'], ...array_column($observation['website_services'], 'name')]));

        foreach ($observation['demand'] as $demand) {
            if ($demand['group'] !== 'confirm' || $this->saysNothingNew($demand['keyword'], $known) || collect($rows)->contains(fn (array $r): bool => ($r['demand']['keyword'] ?? null) === $demand['keyword'])) {
                continue;
            }

            $rows[$demand['keyword']] = ['name' => $demand['keyword'], 'source' => 'search demand', 'quote' => null, 'url' => null, 'demand' => $demand];
        }

        $rows = array_filter($rows, fn (array $r): bool => ! in_array(ServiceIdentity::canonical($r['name']), [...$listed, ...$categories], true));
        usort($rows, fn (array $a, array $b): int => (int) ($b['demand']['volume'] ?? 0) <=> (int) ($a['demand']['volume'] ?? 0));

        return array_map(function (array $row) use ($observation): array {
            $demand = $row['demand'];
            $label = $row['source'] === 'website' ? $row['name'] : "\u{201C}{$row['name']}\u{201D}";

            return $this->candidate(Engine::TYPE_UNCONFIRMED_SERVICE, 'service:'.$row['name'], 'Do you offer '.$label.'?', [
                'service' => $row['name'],
                'keyword' => $demand['keyword'] ?? null,
                'volume' => $demand['volume'] ?? null,
                'summary' => ($row['source'] === 'website' ? 'Your website mentions it. ' : 'Customers search for it. ')
                    .'It is not confirmed on the Google profile evidence.',
                'why_it_matters' => isset($demand['volume'])
                    ? number_format($demand['volume'])." monthly searches for \u{201C}{$demand['keyword']}\u{201D} in {$observation['city']}."
                    : 'No search volume was measured for this wording, so its demand is unknown.',
                'recommended_improvement' => 'Tell me whether you offer it. Nothing is added unless you say yes.',
                'owner_involvement' => 'service_confirmation',
                'evidence' => ['city' => $observation['city'], 'source' => $row['source'], 'quote' => $row['quote'], 'url' => $row['url'], 'keyword' => $demand['keyword'] ?? null, 'volume' => $demand['volume'] ?? null],
                'factors' => [
                    'business_relevance' => $row['source'] === 'website' ? 70 : 45,
                    'local_demand' => $this->demandScore($demand['volume'] ?? null),
                    'commercial_intent' => $this->intentScore($demand['keyword'] ?? $row['name']),
                    'feasibility' => 45,
                ],
                'success_measurement' => ['Once listed, measure the related search and compare over time.'],
            ]);
        }, array_slice($rows, 0, config('continuous_intelligence.limits.confirm')));
    }

    /** Comparable businesses showing clearly more customer reviews in the same results. */
    private function trust(array $observation): array
    {
        $reviews = $observation['business']['reviews'];
        $rivals = collect($observation['ranking'])->flatMap(fn (array $s): array => $s['competitors'])
            ->filter(fn (array $c): bool => $c['top3'] > 0 && $c['review_count'] !== null)
            ->unique('place_id');

        if ($reviews === null || $rivals->count() < 3) {
            return [];
        }

        $median = (int) $rivals->median('review_count');

        if ($median < max(config('continuous_intelligence.rules.trust_review_minimum'), $reviews * config('continuous_intelligence.rules.trust_review_ratio'))) {
            return [];
        }

        return [$this->candidate(Engine::TYPE_COMPETITOR_GAP, 'trust:reviews', 'Build up genuine customer reviews', [
            'summary' => "You have {$reviews} Google review".($reviews === 1 ? '' : 's').". The {$rivals->count()} comparable businesses seen in the top three have a median of {$median}.",
            'why_it_matters' => ucfirst($observation['business']['customers']).' compare reviews before choosing. This shows a difference, not the cause of any ranking.',
            'recommended_improvement' => 'Ask every real customer for an honest review, without incentives or filtering.',
            'owner_involvement' => 'approval',
            'evidence' => ['own_reviews' => $reviews, 'median_competitor_reviews' => $median, 'competitors' => $rivals->take(5)->values()->all()],
            'prepared' => ['title' => 'Review request message', 'text' => "Thank you for choosing {$observation['business']['name']}. If you have a minute, would you share your honest experience in a Google review? Every comment helps us improve."],
            'factors' => ['business_relevance' => 100, 'visibility_gap' => (int) round((1 - $reviews / max($median, 1)) * 100), 'commercial_intent' => 70, 'feasibility' => 75],
            'success_measurement' => ['Compare review count and rating at the next profile check.'],
        ])];
    }

    /** A search that could not be measured is a research need, never a poor ranking. */
    private function unmeasured(array $observation): array
    {
        return array_map(fn (string $keyword): array => $this->candidate(Engine::TYPE_UNMEASURED_OFFERING, 'unmeasured:'.$keyword, "Measure \u{201C}{$keyword}\u{201D}", [
            'keyword' => $keyword,
            'summary' => 'No usable map measurement is held for this search, so your position is unknown.',
            'why_it_matters' => 'Without a measurement I cannot say whether nearby customers can find you for it.',
            'recommended_improvement' => 'Include it in the next approved measurement.',
            'evidence' => ['keyword' => $keyword, 'measurement' => 'unavailable'],
            'factors' => ['business_relevance' => 80, 'feasibility' => 60],
        ]), array_slice($observation['unavailable'], 0, 2));
    }

    /** Demand movement and recurring season, from the monthly search history actually held. */
    private function trends(array $observation): array
    {
        $trend = [];
        $season = [];
        $seen = [];
        $asOf = Carbon::parse($observation['demand_at'] ?: $observation['observed_at']);

        foreach ($observation['demand'] as $demand) {
            if ($demand['group'] !== 'customer') {
                continue;
            }

            $months = collect($observation['history'][$demand['keyword']] ?? [])
                ->sortByDesc(fn (array $m): int => $m['year'] * 100 + $m['month'])->values();

            if ($months->count() < 12 || $months->take(12)->avg('search_volume') < config('continuous_intelligence.rules.trend_minimum_volume')) {
                continue;
            }

            $recent = $months->take(3)->avg('search_volume');
            $before = $months->slice(3, 3)->avg('search_volume');
            $change = $before > 0 ? ($recent - $before) / $before : 0.0;

            // "handyman service" and "handyman services" are one movement, not two.
            $same = implode(' ', $this->stems($demand['keyword']));

            if (abs($change) >= config('continuous_intelligence.rules.trend_change') && ! in_array($same, $seen, true)) {
                $seen[] = $same;
                $up = $change > 0;
                $trend[] = $this->candidate(Engine::TYPE_CONTENT, 'trend:'.$demand['keyword'], "Searches for \u{201C}{$demand['keyword']}\u{201D} are ".($up ? 'rising' : 'falling'), [
                    'keyword' => $demand['keyword'],
                    'volume' => $demand['volume'],
                    'summary' => 'The last three months averaged '.number_format($recent).' searches, against '.number_format($before).' in the three before.',
                    'why_it_matters' => $up ? 'Now is a sensible time to show this work clearly.' : 'Expect fewer of these searches; this is demand, not your ranking.',
                    'recommended_improvement' => $up ? 'Publish a short, factual update about this work once you confirm it.' : 'No action needed beyond keeping the profile accurate.',
                    'owner_involvement' => $up ? 'approval' : 'none',
                    'evidence' => ['keyword' => $demand['keyword'], 'change' => round($change, 2), 'recent_average' => (int) $recent, 'previous_average' => (int) $before],
                    'prepared' => $up ? $this->preparedFor($observation, $demand['keyword']) : null,
                    'factors' => ['business_relevance' => 100, 'local_demand' => $this->demandScore($demand['volume']), 'commercial_intent' => $this->intentScore($demand['keyword']), 'feasibility' => $up ? 70 : 20],
                ]);
            }

            // The same two months a year earlier, compared with that year's monthly average.
            $next = [$asOf->copy()->addMonthNoOverflow()->month, $asOf->copy()->addMonthsNoOverflow(2)->month];
            $ahead = $months->take(12)->whereIn('month', $next);
            $average = $months->take(12)->avg('search_volume');

            if ($ahead->count() === 2 && $ahead->avg('search_volume') >= $average * config('continuous_intelligence.rules.season_uplift')) {
                $names = collect($next)->map(fn (int $m): string => Carbon::create(2000, $m, 1)->format('F'))->implode(' and ');
                $season[] = $this->candidate(Engine::TYPE_SEASONAL, 'season:'.$demand['keyword'], "Get ready for {$names}: \u{201C}{$demand['keyword']}\u{201D}", [
                    'keyword' => $demand['keyword'],
                    'volume' => $demand['volume'],
                    'summary' => "Last year {$names} averaged ".number_format($ahead->avg('search_volume')).' searches, against a monthly average of '.number_format($average).'.',
                    'why_it_matters' => 'Demand for this search was higher at this time last year. It may or may not repeat.',
                    'recommended_improvement' => 'Confirm availability and any offer, then approve a short update before the period starts.',
                    'owner_involvement' => 'approval',
                    'evidence' => ['keyword' => $demand['keyword'], 'months' => $next, 'season_average' => (int) $ahead->avg('search_volume'), 'year_average' => (int) $average],
                    'prepared' => $this->preparedFor($observation, $demand['keyword']),
                    'factors' => ['business_relevance' => 100, 'local_demand' => $this->demandScore($demand['volume']), 'commercial_intent' => $this->intentScore($demand['keyword']), 'feasibility' => 65],
                ]);
            }
        }

        return [
            ...array_slice($trend, 0, config('continuous_intelligence.limits.trend')),
            ...array_slice($season, 0, config('continuous_intelligence.limits.seasonal')),
        ];
    }

    /** The profile improvements the retained assessment ranked highest, with the work already drafted. */
    private function profile(array $observation): array
    {
        $priorities = array_filter($observation['priorities'], fn (array $p): bool => ($observation['recurring_complaints'] ?? 0) > 0
            || ! str_starts_with((string) $p['improvement'], 'Resolve recurring problems'));

        return array_map(function (array $priority) use ($observation): array {
            $area = (string) $priority['area'];
            $prepared = match ($area) {
                'description' => $observation['prepared']['description'][0] ?? null,
                'posts' => $observation['prepared']['posts'][0] ?? null,
                default => null,
            };

            return $this->candidate(Engine::TYPE_PROFILE_IMPROVEMENT, 'profile:'.$area, rtrim((string) $priority['improvement'], '.'), [
                'summary' => 'Found in the profile assessment: '.$area.'.',
                'why_it_matters' => 'A complete, accurate profile helps '.$observation['business']['customers'].' decide to contact you.',
                'recommended_improvement' => (string) $priority['improvement'],
                'owner_involvement' => 'approval',
                'evidence' => ['area' => $area, 'needs' => $priority['needs'] ?? null],
                'prepared' => $prepared,
                'factors' => ['business_relevance' => 100, 'commercial_intent' => 60, 'feasibility' => 85],
            ]);
        }, array_slice(array_values($priorities), 0, config('continuous_intelligence.limits.profile')));
    }

    private function candidate(string $type, string $key, string $title, array $values): array
    {
        return [
            'type' => $type,
            'offering' => $values['service'] ?? $values['keyword'] ?? $title,
            'offering_key' => Str::limit(Str::slug($key), 120, ''),
            'keyword_cluster' => isset($values['keyword']) ? ['keyword' => $values['keyword'], 'volume' => $values['volume'] ?? null] : null,
            'volume' => $values['volume'] ?? null,
            'title' => Str::limit($title, 200),
            'summary' => $values['summary'],
            'why_it_matters' => $values['why_it_matters'],
            'recommended_improvement' => $values['recommended_improvement'],
            'owner_involvement' => $values['owner_involvement'] ?? 'none',
            'evidence' => $values['evidence'],
            'factors' => $values['factors'],
            'success_measurement' => $values['success_measurement'] ?? [],
            'future_action' => ['prepared' => $values['prepared'] ?? null],
        ];
    }

    /** @return array{0: int, 1: int, 2: int} found, top three, valid points */
    public function coverage(array $scan): array
    {
        $points = array_filter($scan['points'], fn (array $p): bool => ($p['status'] ?? null) !== 'provider_failure');

        return [
            count(array_filter($points, fn (array $p): bool => $p['position'] !== null)),
            count(array_filter($points, fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3)),
            count($points),
        ];
    }

    /** Ready-to-approve text already drafted from this business's own evidence, when one fits. */
    private function preparedFor(array $observation, string $keyword): ?array
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($keyword)), fn (string $w): bool => mb_strlen($w) > 2 && ! in_array($w, ['near', 'best', 'with', 'the', 'and', 'for'], true));

        foreach ($observation['prepared']['posts'] as $post) {
            $text = mb_strtolower($post['title'].' '.$post['text']);

            // A review reply is not a post, and sharing one word is not being about the search.
            if ($words !== [] && str_starts_with($post['title'], 'Post') && collect($words)->every(fn (string $w): bool => preg_match('/\b'.preg_quote(rtrim($w, 's'), '/').'s?\b/u', $text) === 1)) {
                return $post;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function stems(string $text): array
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($text)), fn (string $w): bool => mb_strlen($w) > 3 && ! in_array($w, ['near', 'with', 'best', 'fresh', 'online'], true));

        return array_values(array_unique(array_map(fn (string $w): string => mb_substr($w, 0, 5), $words)));
    }

    /** A search that only repeats the business type, or a service already being asked about. */
    private function saysNothingNew(string $keyword, array $known): bool
    {
        $stems = $this->stems($keyword);

        if ($stems === [] || array_diff($stems, $known) === []) {
            return true;
        }

        // "flowers" adds nothing for a florist.
        return count($stems) === 1 && collect($known)->contains(fn (string $k): bool => mb_substr($k, 0, 3) === mb_substr($stems[0], 0, 3));
    }

    private function related(array $observation, string $name): ?array
    {
        $words = array_filter(preg_split('/\W+/', mb_strtolower($name)), fn (string $w): bool => mb_strlen($w) > 3 && ! in_array($w, ['repair', 'repairs', 'work', 'service', 'services', 'installation'], true));
        $rows = array_filter($observation['demand'], fn (array $d): bool => $words !== [] && collect($words)->every(fn (string $w): bool => str_contains(mb_strtolower($d['keyword']), mb_substr($w, 0, 6))));

        // A shared word is not shared intent: "water heater repair" is not "water heater installation".
        $rows = array_filter($rows, fn (array $d): bool => $this->taxonomy->actionsCompatible($name, $d['keyword']));

        return collect($rows)->sortByDesc('volume')->first();
    }

    public function intent(string $keyword): string
    {
        return $this->taxonomy->action($keyword) ?? 'local service discovery';
    }

    private function demandScore(?int $volume): ?int
    {
        return $volume === null ? null : (int) min(100, round(log10(max($volume, 1)) * 25));
    }

    private function intentScore(string $keyword): int
    {
        return preg_match('/\b(near me|emergency|book|appointment|quote|repair|install|buy|order|delivery|24)\b/i', $keyword) ? 90 : 65;
    }
}
