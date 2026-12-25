<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * The searches worth an owner's attention, from measured demand, the classification of intent and
 * relevance, and measured map positions. Demand, rankings and customers are never confused.
 */
class SearchDemand
{
    /** What the searcher needs done. First match wins. */
    private const NEEDS = [
        'comparing prices' => '/\b(rates?|prices?|cost|cheap|affordable|how much|estimate|quote)\b/i',
        'emergency' => '/\b(emergency|urgent|24 ?hour|same day)\b/i',
        'repair' => '/\b(repairs?|fix|fixing)\b/i',
        'installation' => '/\b(install\w*|mounting|assembly)\b/i',
        'replacement' => '/\b(replace\w*)\b/i',
        'maintenance' => '/\b(maintenance|cleaning|tune ?up)\b/i',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $items  provider demand rows: keyword, search_volume, monthly_searches
     * @param  array<string, mixed>  $intent  classification groups by name
     * @param  array<int, array{keyword: string, found: int, top3: int, total: int, related_top3?: int}>  $visibility
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $items, array $intent, array $visibility, array $offerings, array $services = [], string $category = ''): array
    {
        $group = [];
        foreach (['acquisition_keywords' => 'customer', 'informational_topics' => 'research', 'candidate_services' => 'confirm',
            'own_brand_keywords' => 'brand', 'competitor_brand_keywords' => 'brand', 'rejected_candidates' => 'excluded'] as $key => $name) {
            foreach ((array) ($intent[$key] ?? []) as $row) {
                // Another wording of a search already held is a duplicate, not an irrelevant search.
                if (($row['rejection_reason'] ?? $row['why_it_matters'] ?? $row['reason'] ?? null) === 'duplicate_wording') {
                    continue;
                }
                $group[$this->key((string) ($row['keyword'] ?? ''))] = $name;
            }
        }
        $measured = [];
        foreach ($visibility as $scan) {
            $measured[$this->key($scan['keyword'])] = $scan;
        }
        $demand = [];
        foreach ($items as $item) {
            $demand[$this->key((string) $item['keyword'])] = $item;
        }

        $rows = [];
        foreach (array_unique([...array_keys($demand), ...array_keys($measured)]) as $key) {
            $item = $demand[$key] ?? null;
            $scan = $measured[$key] ?? null;
            $keyword = (string) ($item['keyword'] ?? $scan['keyword']);
            $need = 'general';
            foreach (self::NEEDS as $name => $pattern) {
                if (preg_match($pattern, $keyword) === 1) {
                    $need = $name;
                    break;
                }
            }
            $relevance = (new SearchRelevance)->classify($keyword, $offerings);
            $class = $group[$key] ?? ($relevance['commercial'] ? 'customer' : 'excluded');
            // A search for something the business advertises, and which was measured, is not discarded.
            if ($class === 'excluded' && $scan !== null && $relevance['commercial'] && $relevance['offered']) {
                $class = 'customer';
            }
            // A service the business itself advertises cannot be called irrelevant: it awaits the owner.
            if ($class === 'excluded' && $this->names($keyword, $services)) {
                $class = 'confirm';
            }
            if ($class === 'excluded' && $category !== '' && trim((string) preg_replace('/\b(near me|nearby)\b/', '', $this->key($keyword))) === $this->key($category)) {
                $class = 'customer';
            }
            // A search for a tool or information is not a customer, whatever a classifier said.
            if ($class === 'customer' && $relevance['intent'] === 'informational' && $need !== 'comparing prices') {
                $class = 'excluded';
            }
            // Price research is people preparing to hire; it is shown, not counted as a visibility gap.
            if ($need === 'comparing prices' && $relevance['offered'] && $class !== 'brand') {
                $class = 'price';
            }
            $rows[] = ['keyword' => $keyword, 'volume' => isset($item['search_volume']) ? (int) $item['search_volume'] : null,
                'trend' => $this->trend((array) ($item['monthly_searches'] ?? [])), 'need' => $need, 'group' => $class,
                'found' => $scan['found'] ?? null, 'top3' => $scan['top3'] ?? null, 'total' => $scan['total'] ?? null,
                'related_top3' => $scan['related_top3'] ?? null];
        }
        usort($rows, fn (array $a, array $b): int => [$b['volume'] ?? -1, $a['keyword']] <=> [$a['volume'] ?? -1, $b['keyword']]);

        return $rows;
    }

    /** @param  array<int, string>  $services */
    private function names(string $keyword, array $services): bool
    {
        $text = ' '.$this->key($keyword).' ';

        return array_filter($services, fn (string $service): bool => $this->key($service) !== '' && str_contains($text, ' '.$this->key($service).' ')) !== [];
    }

    /**
     * One row per distinct need for the owner: word-order and place variants of the same search share an estimate.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function distinct(array $rows, string $city): array
    {
        $seen = [];

        return array_values(array_filter($rows, function (array $row) use (&$seen, $city): bool {
            $words = preg_split('/\W+/', mb_strtolower($row['keyword']), -1, PREG_SPLIT_NO_EMPTY);
            $drop = [...preg_split('/\W+/', mb_strtolower($city)), 'in', 'the', 'a', 'tx', 'il', 'ny', 'texas', 'illinois'];
            $words = array_map(fn (string $w): string => ['bbq' => 'barbecue', 'restaurants' => 'restaurant', 'repairs' => 'repair', 'services' => 'service'][$w] ?? $w, array_diff($words, $drop));
            sort($words);
            $key = implode(' ', array_unique($words)).'|'.($row['total'] === null ? 'x' : 'm');
            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));
    }

    /** @param  array<int, array{year?: int, month?: int, search_volume?: ?int}>  $months */
    private function trend(array $months): ?string
    {
        usort($months, fn (array $a, array $b): int => [$b['year'] ?? 0, $b['month'] ?? 0] <=> [$a['year'] ?? 0, $a['month'] ?? 0]);
        $values = array_values(array_filter(array_column($months, 'search_volume'), is_numeric(...)));
        if (count($values) < 12 || array_sum($values) < 600) {
            return null;
        }
        $recent = array_sum(array_slice($values, 0, 3)) / 3;
        $year = array_sum(array_slice($values, 0, 12)) / 12;

        return $recent >= $year * 1.2 ? 'higher lately' : ($recent <= $year * 0.8 ? 'lower lately' : 'steady');
    }

    private function key(string $keyword): string
    {
        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($keyword)));
    }
}
