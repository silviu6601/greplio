<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\ProviderPurchase;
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
        $age = function (string $kind, ?string $at) use (&$freshness): bool {
            $limit = (int) config("continuous_intelligence.freshness_days.{$kind}");
            $due = $at === null ? null : Carbon::parse($at)->addDays($limit);
            $stale = $due === null || $due->isPast();
            // The oldest measurement of a kind sets what is shown for that kind.
            if (! isset($freshness[$kind]) || (string) $at < (string) $freshness[$kind]['observed_at']) {
                $freshness[$kind] = ['observed_at' => $at, 'stale' => $stale, 'due_at' => $due?->toIso8601String(), 'days' => $limit];
            }

            return $stale;
        };

        $lifecycle = app(KeywordLifecycle::class);
        $eligible = $lifecycle->refreshableDemand($observation);
        foreach ($observation['ranking'] as $keyword => $scan) {
            if (in_array($keyword, $eligible, true) && $age('ranking', $scan['observed_at'] ?? null)) {
                $items[] = ['kind' => 'ranking', 'keyword' => $keyword, 'points' => count($scan['points']), 'estimated_usd' => round(count($scan['points']) * $units['map_point'], 4)];
            }
        }
        // Nothing new is measured for a business that may not be operating.
        $open = ($observation['business']['operating']['eligible'] ?? true) !== false;
        $waiting = $open ? $lifecycle->awaitingDemand($observation) : [];
        $demandStale = $age('demand', $observation['demand_at'] ?? null);
        if ($demandStale && $eligible !== []) {
            $items[] = ['kind' => 'demand', 'keywords' => count($eligible), 'estimated_usd' => $units['volume_batch']];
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
        if ($age('profile', $observation['profile_at'] ?? null)) {
            $items[] = ['kind' => 'profile', 'estimated_usd' => $units['listing']];
        }

        // The most visible comparable businesses; their website is public and costs nothing to read.
        foreach (array_slice((array) ($observation['competitors'] ?? []), 0, config('continuous_intelligence.limits.competitors'), true) as $id => $competitor) {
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
}
