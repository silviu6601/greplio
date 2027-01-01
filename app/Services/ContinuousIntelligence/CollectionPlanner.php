<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\ProspectSettingsService;
use Illuminate\Support\Carbon;

/** What is stale, what it would cost to renew, and whether renewing it is allowed. Plans only. */
class CollectionPlanner
{
    /**
     * @param  array<string, mixed>  $observation
     * @return array{items: array<int, array<string, mixed>>, estimated_usd: float, blocked: ?string, freshness: array<string, array<string, mixed>>}
     */
    public function plan(array $observation): array
    {
        $units = config('continuous_intelligence.unit_usd');
        $items = [];
        $freshness = [];
        // Nothing new is measured for a business that may not be operating.
        $open = ($observation['business']['operating']['eligible'] ?? true) !== false;
        $age = function (string $kind, ?string $at) use (&$freshness): bool {
            $limit = (int) config("continuous_intelligence.freshness_days.{$kind}");
            if ($at === null) {
                $freshness[$kind] ??= ['observed_at' => null, 'oldest_observed_at' => null, 'stale' => true, 'due_at' => null, 'days' => $limit];

                return true;
            }
            $due = $at === null ? null : Carbon::parse($at)->addDays($limit);
            $stale = $due === null || $due->isPast();
            // The displayed date is the latest successful measurement, while
            // staleness is governed by the oldest still-active measurement.
            if (! isset($freshness[$kind])) {
                $freshness[$kind] = ['observed_at' => $at, 'oldest_observed_at' => $at, 'stale' => $stale, 'due_at' => $due?->toIso8601String(), 'days' => $limit];
            } else {
                if ((string) $at > (string) $freshness[$kind]['observed_at']) {
                    $freshness[$kind]['observed_at'] = $at;
                }
                if ((string) $at < (string) $freshness[$kind]['oldest_observed_at']) {
                    $freshness[$kind]['oldest_observed_at'] = $at;
                    $freshness[$kind]['stale'] = $stale;
                    $freshness[$kind]['due_at'] = $due?->toIso8601String();
                }
            }

            return $stale;
        };

        foreach ($observation['ranking'] as $keyword => $scan) {
            $usable = MeasurementState::usablePoints($scan);
            // A scan whose points all failed is an attempt, not a measurement. It never advances
            // ranking freshness. It stays eligible for collection or a later attempt instead of
            // becoming permanently unmeasurable.
            if ($usable === 0) {
                $age('ranking', null);
                if ($open) {
                    // A failed scan is an attempt, not a measurement. It stays eligible: when the
                    // provider tasks are already completed the ledger re-reads them for free, and
                    // only a genuinely missing point is priced as a new purchase.
                    $points = max(1, count((array) ($scan['points'] ?? [])));
                    $recoverable = $this->recoverablePoints($scan, $keyword, $observation);
                    $items[] = ['kind' => 'ranking', 'keyword' => $keyword, 'points' => $points,
                        'estimated_usd' => $recoverable >= $points ? 0.0 : round($points * $units['map_point'], 4),
                        'retry_failed' => true, 'recoverable_points' => $recoverable];
                }

                continue;
            }
            if ($age('ranking', $scan['observed_at'] ?? null)) {
                $items[] = ['kind' => 'ranking', 'keyword' => $keyword, 'points' => $usable, 'estimated_usd' => round($usable * $units['map_point'], 4)];
            }
        }
        $lifecycle = app(KeywordLifecycle::class);
        $waiting = $open ? $lifecycle->awaitingDemand($observation) : [];
        $demandStale = $age('demand', $observation['demand_at'] ?? null);
        if ($demandStale) {
            $items[] = ['kind' => 'demand', 'keywords' => count($observation['demand']) + count((array) ($observation['discovered'] ?? [])), 'estimated_usd' => $units['volume_batch']];
        }
        // Newly found searches are measured together, at most once per discovery period.
        $lastBatch = $observation['discovered_demand_at'] ?? null;
        if (! $demandStale && $waiting !== [] && ($lastBatch === null || Carbon::parse($lastBatch)->addDays((int) config('continuous_intelligence.freshness_days.discovery'))->isPast())) {
            $items[] = ['kind' => 'new_demand', 'keywords' => count($waiting), 'estimated_usd' => $units['volume_batch']];
        }
        // A qualified search gets a small grid around the same centre as the measurements already held.
        $configured = collect((array) $observation['ranking'])->contains(fn (array $scan): bool => isset($scan['configuration']['latitude']));
        foreach ($configured && $open ? $lifecycle->awaitingMap($observation) : [] as $keyword) {
            $items[] = ['kind' => 'new_ranking', 'keyword' => $keyword, 'points' => 9, 'estimated_usd' => round(9 * $units['map_point'], 4)];
        }
        // A paid Maps task submitted by an earlier cycle and since completed is collected now
        // regardless of freshness, so queued collection actually progresses.
        foreach ((array) ($observation['pending_measurements'] ?? []) as $keyword => $pending) {
            if (! is_string($keyword)) {
                continue;
            }
            $kind = is_array($pending) ? ($pending['kind'] ?? 'ranking') : 'ranking';
            if (isset($observation['ranking'][$keyword])) {
                $points = count($observation['ranking'][$keyword]['points'] ?? []);
                $items[] = ['kind' => $kind, 'keyword' => $keyword, 'points' => $points, 'estimated_usd' => round($points * $units['map_point'], 4)];
            } elseif ($kind === 'new_ranking') {
                // A brand-new keyword queued at the provider keeps its first measurement.
                $items[] = ['kind' => 'new_ranking', 'keyword' => $keyword, 'points' => 9, 'estimated_usd' => round(9 * $units['map_point'], 4)];
            }
        }
        if ($age('profile', $observation['profile_at'] ?? null)) {
            $items[] = ['kind' => 'profile', 'estimated_usd' => $units['listing']];
        }

        // The most visible comparable businesses; their website is public and costs nothing to read.
        $competitors = array_filter(
            array_slice((array) ($observation['competitors'] ?? []), 0, config('continuous_intelligence.limits.competitors'), true),
            fn (array $competitor): bool => ($competitor['comparable'] ?? true) === true,
        );
        foreach ($competitors as $id => $competitor) {
            $base = ['place_id' => $id, 'name' => $competitor['name']];
            if ($age('competitor', $competitor['sources']['hours']['at'] ?? null)) {
                $items[] = ['kind' => 'competitor_listing', ...$base, 'estimated_usd' => $units['listing']];
            }
            if ($age('competitor', $competitor['sources']['posts']['at'] ?? null)) {
                $items[] = ['kind' => 'competitor_posts', ...$base, 'estimated_usd' => $units['posts']];
            }
            if (filled($competitor['website']) && $age('competitor', $competitor['sources']['website_info']['at'] ?? null)) {
                $items[] = ['kind' => 'competitor_website', ...$base, 'estimated_usd' => 0.0];
            }
        }

        $authorization = app(CollectionAuthorization::class);
        if ($authorization->covers((string) ($observation['business']['place_id'] ?? ''))) {
            $items = $authorization->items($observation);
        }

        // One measurement per keyword, even when a stale scan and a pending recovery coincide.
        $items = collect($items)->unique(fn (array $item): string => $item['kind'].':'.($item['keyword'] ?? $item['name'] ?? $item['place_id'] ?? ''))->values()->all();

        $estimated = round(array_sum(array_column($items, 'estimated_usd')), 4);

        return ['items' => $items, 'estimated_usd' => $estimated, 'blocked' => $this->blocked($observation, $estimated), 'freshness' => $freshness];
    }

    private function blocked(array $observation, float $estimated): ?string
    {
        if ($estimated <= 0) {
            return null;
        }
        if (config('services.dataforseo.spending_paused') || app(ProspectSettingsService::class)->paused()) {
            return 'spending_paused';
        }
        if (! config('continuous_intelligence.paid_refresh_enabled')) {
            return 'paid_refresh_off';
        }
        $spent = (float) ProviderPurchase::query()
            ->where('business', $observation['business']['place_id'])
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_usd');

        return $spent + $estimated > (float) config('continuous_intelligence.monthly_cap_per_location_usd') ? 'monthly_cap' : null;
    }

    /**
     * How many failed points of a scan already have a completed, still-valid provider result, so
     * re-running the scan reads them without buying anything again.
     *
     * @param  array<string, mixed>  $scan
     * @param  array<string, mixed>  $observation
     */
    private function recoverablePoints(array $scan, string $keyword, array $observation): int
    {
        $language = (string) ($scan['configuration']['language'] ?? $observation['market']['language'] ?? $observation['language'] ?? '');
        $business = (string) ($observation['business']['place_id'] ?? '');
        if ($language === '' || $business === '') {
            return 0;
        }
        $wanted = collect((array) ($scan['points'] ?? []))
            ->filter(fn (array $p): bool => is_numeric($p['lat'] ?? null) && is_numeric($p['lng'] ?? null))
            ->map(fn (array $p): string => number_format((float) $p['lat'], 6, '.', '').','.number_format((float) $p['lng'], 6, '.', '').','.DataForSeoClient::mapZoom().'z')
            ->values()
            ->all();
        if ($wanted === []) {
            return 0;
        }

        $found = ProviderPurchase::query()
            ->whereIn('endpoint', ['v3/serp/google/maps/task_post', 'v3/serp/google/maps/live/advanced'])
            ->where('status', 'completed')
            ->where('business', $business)
            ->where('valid_until', '>', now())
            ->whereRaw('lower(json_unquote(json_extract(params, "$.keyword"))) = ?', [mb_strtolower($keyword)])
            ->whereRaw('lower(json_unquote(json_extract(params, "$.language_code"))) = ?', [mb_strtolower($language)])
            ->pluck('params');

        $held = $found
            ->map(fn (mixed $params): array => is_array($params) ? $params : (array) json_decode((string) $params, true))
            ->pluck('location_coordinate')
            ->filter()
            ->unique()
            ->all();

        return count(array_intersect($wanted, array_map('strval', $held)));
    }
}
