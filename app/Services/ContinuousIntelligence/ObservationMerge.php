<?php

namespace App\Services\ContinuousIntelligence;

/**
 * Several readings of one business become one: each measurement, competitor field, demand batch
 * and profile reading is taken from whichever holds the newest, so nothing bought is bought again.
 */
class ObservationMerge
{
    /**
     * @param  array<int, ?array<string, mixed>>  $readings
     * @return ?array<string, mixed>
     */
    public function of(array $readings): ?array
    {
        $readings = array_values(array_filter($readings));
        if ($readings === []) {
            return null;
        }
        usort($readings, fn (array $a, array $b): int => strcmp((string) ($b['observed_at'] ?? ''), (string) ($a['observed_at'] ?? '')));
        $merged = array_shift($readings);

        foreach ($readings as $other) {
            $merged = $this->overlay($merged, $other);
        }

        return $merged;
    }

    private function overlay(array $base, array $other): array
    {
        $newer = fn (?string $theirs, ?string $ours): bool => (string) $theirs > (string) $ours;
        $demandIsNewer = $newer($other['demand_at'] ?? null, $base['demand_at'] ?? null);
        $profileIsNewer = $newer($other['profile_at'] ?? null, $base['profile_at'] ?? null);

        foreach ((array) ($other['ranking'] ?? []) as $keyword => $scan) {
            $held = $base['ranking'][$keyword] ?? null;
            $scanIsNewer = $newer($scan['observed_at'] ?? null, $held['observed_at'] ?? null);
            $heldUsable = $held === null ? 0 : $this->usablePoints($held);
            $scanUsable = $this->usablePoints($scan);
            // A successful reading always beats an unavailable attempt, whatever their timestamps.
            if ($held === null || ($heldUsable === 0 && $scanUsable > 0)) {
                if ($held !== null && $heldUsable === 0 && $scanUsable > 0) {
                    $scan['last_attempt'] = $held['observed_at'] ?? null;
                }
                $base['ranking'][$keyword] = $scan;
            } elseif ($scanIsNewer && ! ($scanUsable === 0 && $heldUsable > 0)) {
                $base['ranking'][$keyword] = $scan;
            } elseif ($scanUsable === 0 && $heldUsable > 0) {
                // Keep the valid reading and remember that the latest attempt failed.
                $base['ranking'][$keyword]['last_attempt'] = $scan['observed_at'] ?? null;
            }
        }

        $demand = collect((array) ($base['demand'] ?? []))->keyBy('keyword');
        foreach ((array) ($other['demand'] ?? []) as $row) {
            $held = $demand->get($row['keyword']);
            $checkedLater = $newer($row['demand_checked_at'] ?? null, $held['demand_checked_at'] ?? null);
            if ($held === null || $checkedLater || ($demandIsNewer && ! $newer($held['demand_checked_at'] ?? null, $row['demand_checked_at'] ?? null))) {
                $demand[$row['keyword']] = $row;
            }
        }
        $base['demand'] = $demand->values()->all();
        if ($demandIsNewer) {
            $base['demand_at'] = $other['demand_at'];
            $base['history'] = [...(array) ($base['history'] ?? []), ...(array) ($other['history'] ?? [])];
        }
        // A timestamp without at least one measured volume is an attempt, not a measurement. This
        // also repairs older cycles that advanced demand freshness on an unavailable provider run.
        if (! collect((array) ($base['demand'] ?? []))->contains(fn (array $row): bool => is_numeric($row['volume'] ?? null))) {
            $base['demand_at'] = null;
        }

        if ($profileIsNewer) {
            $base['profile_at'] = $other['profile_at'];
            foreach (['own_hours', 'listed_services'] as $field) {
                $base[$field] = $other[$field] ?? $base[$field] ?? null;
            }
            foreach (['rating', 'reviews'] as $field) {
                $base['business'][$field] = $other['business'][$field] ?? $base['business'][$field] ?? null;
            }
        }

        foreach ((array) ($other['competitors'] ?? []) as $id => $competitor) {
            if (! isset($base['competitors'][$id])) {
                $base['competitors'][$id] = $competitor;

                continue;
            }
            foreach ((array) ($competitor['sources'] ?? []) as $field => $source) {
                if ($newer($source['at'] ?? null, $base['competitors'][$id]['sources'][$field]['at'] ?? null)) {
                    $base['competitors'][$id][$field] = $competitor[$field] ?? null;
                    $base['competitors'][$id]['sources'][$field] = $source;
                    if ($field === 'hours') {
                        $base['competitors'][$id]['rating'] = $competitor['rating'] ?? null;
                        $base['competitors'][$id]['reviews'] = $competitor['reviews'] ?? null;
                    }
                }
            }
        }

        $discovered = collect((array) ($base['discovered'] ?? []))->keyBy('keyword');
        foreach ((array) ($other['discovered'] ?? []) as $row) {
            $held = $discovered->get($row['keyword']);
            if ($held === null || $newer($row['measured_at'] ?? null, $held['measured_at'] ?? null)
                || $newer($row['demand_checked_at'] ?? null, $held['demand_checked_at'] ?? null)) {
                $discovered[$row['keyword']] = $row;
            }
        }
        $base['discovered'] = $discovered->values()->all();

        foreach (['ai_discovery_at', 'api_discovery_at', 'api_discovery_fingerprint', 'api_discovery_status', 'discovered_demand_at'] as $field) {
            if ($newer($other[$field] ?? null, $base[$field] ?? null)) {
                $base[$field] = $other[$field];
            }
        }
        $base['api_discovery_succeeded'] = array_values(array_unique([
            ...(array) ($base['api_discovery_succeeded'] ?? []),
            ...(array) ($other['api_discovery_succeeded'] ?? []),
        ]));
        $base['rejected'] = array_values(array_unique([...(array) ($base['rejected'] ?? []), ...(array) ($other['rejected'] ?? [])]));
        $base['candidate_keywords'] = array_values(array_unique([...(array) ($base['candidate_keywords'] ?? []), ...(array) ($other['candidate_keywords'] ?? [])]));
        // The newest reading owns the current intent: once a queued measurement is completed and
        // cleared, an older reading must not resurrect it.
        if (! array_key_exists('pending_measurements', $base)) {
            $base['pending_measurements'] = $other['pending_measurements'] ?? [];
        }

        // Parts an older version did not keep are taken from whichever reading has them.
        return $base + $other;
    }

    /** @param  array<string, mixed>  $scan */
    private function usablePoints(array $scan): int
    {
        return count(array_filter((array) ($scan['points'] ?? []), fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure'));
    }
}
