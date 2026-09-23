<?php

namespace App\Services\LocalSeo;

use App\Models\LocalVisibilityIntelligence;
use App\Models\Location;

/**
 * Step 36B — canonical recurring competitors.
 *
 * Competitors are the businesses Local Visibility actually observed repeatedly
 * across its measured searches. `people_also_search` is stored as related
 * evidence and is never treated as a competitor.
 */
class LocalSeoCompetitorResolver
{
    public const MAX_COMPETITORS = 3;

    public const MIN_RECURRENCE = 2;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recurringFor(Location $location, int $limit = self::MAX_COMPETITORS): array
    {
        $rows = LocalVisibilityIntelligence::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', ['ok', 'ready', 'complete', 'current'])
            ->orderByDesc('generated_at')
            ->limit(20)
            ->get();

        $observed = [];

        foreach ($rows as $row) {
            $competitors = data_get($row->payload, 'competitors_to_watch', []);

            if (! is_array($competitors)) {
                continue;
            }

            foreach ($competitors as $competitor) {
                if (! is_array($competitor)) {
                    continue;
                }

                $name = trim((string) ($competitor['name'] ?? ''));

                if ($name === '') {
                    continue;
                }

                $key = $this->key($name);
                $observed[$key] ??= [
                    'competitor_key' => $key,
                    'name' => $name,
                    'recurrence' => 0,
                    'search_support' => 0,
                    'best_observed_position' => null,
                    'rating' => null,
                    'review_count' => null,
                ];

                /*
                 * Local Visibility already counted how often the business was
                 * observed across its measured searches; a competitor that only
                 * appears in one measurement is not a recurring competitor.
                 */
                $observed[$key]['recurrence'] += max(1, (int) ($competitor['recurrence'] ?? 1));
                $observed[$key]['search_support']++;

                $position = $competitor['best_observed_position'] ?? null;

                if (is_numeric($position)) {
                    $current = $observed[$key]['best_observed_position'];
                    $observed[$key]['best_observed_position'] = $current === null
                        ? (int) $position
                        : min((int) $current, (int) $position);
                }

                foreach (['rating', 'review_count'] as $metric) {
                    if (is_numeric($competitor[$metric] ?? null)) {
                        $observed[$key][$metric] = $metric === 'rating'
                            ? (float) $competitor[$metric]
                            : (int) $competitor[$metric];
                    }
                }
            }
        }

        /* Recurrence is the trust signal: one mention is not a competitor. */
        $recurring = array_values(array_filter(
            $observed,
            fn (array $row): bool => $row['recurrence'] >= self::MIN_RECURRENCE,
        ));

        usort($recurring, fn (array $a, array $b): int => [$b['recurrence'], $a['best_observed_position'] ?? 99, $a['name']]
            <=> [$a['recurrence'], $b['best_observed_position'] ?? 99, $b['name']]);

        return array_slice($recurring, 0, $limit);
    }

    public function key(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($name)));
    }
}
