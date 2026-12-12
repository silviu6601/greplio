<?php

namespace App\Services\Prospects;

/**
 * The measured search portfolio is frozen by the scans that were actually run.
 * Research that later favours another term adds a candidate for the next
 * measurement; it never relabels what was measured.
 */
class TrackingPortfolio
{
    /**
     * @param  array<string, mixed>  $demand
     * @param  array<string, mixed>  $visibility
     * @return array<string, mixed>
     */
    public function freeze(array $demand, array $visibility): array
    {
        $scans = collect((array) ($visibility['geographic'] ?? []))
            ->filter(fn (mixed $scan): bool => is_array($scan) && filled($scan['keyword'] ?? null));

        if ($scans->isEmpty()) {
            return $demand;
        }

        $selected = collect([...(array) ($demand['geo_tracking_candidates'] ?? []), ...(array) ($demand['future_tracking_candidates'] ?? [])])
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['keyword'] ?? null));
        $known = collect((array) ($demand['acquisition_keywords'] ?? []))->merge($selected);
        // Exact wording only: a different spelling is a different measurement.
        $key = fn (string $keyword): string => mb_strtolower(trim($keyword));
        $measured = $scans
            ->map(fn (array $scan): array => (array) ($known->first(fn (array $row): bool => $key((string) $row['keyword']) === $key((string) $scan['keyword']))
                ?? ['keyword' => (string) $scan['keyword'], 'intent' => 'unknown', 'why_it_matters' => '']))
            ->unique(fn (array $row): string => $key((string) $row['keyword']))
            ->values();
        $measuredKeys = $measured->map(fn (array $row): string => $key((string) $row['keyword']))->all();

        $demand['geo_tracking_candidates'] = $measured->all();
        $demand['future_tracking_candidates'] = $selected
            ->reject(fn (array $row): bool => in_array($key((string) $row['keyword']), $measuredKeys, true))
            ->unique(fn (array $row): string => $key((string) $row['keyword']))
            ->values()
            ->all();
        $demand['tracking'] = [
            'frozen_at' => (string) $scans->min('observed_at'),
            'keywords' => $measured->pluck('keyword')->all(),
            'configurations' => $scans->pluck('configuration')->filter()->values()->all(),
        ];

        return $demand;
    }
}
