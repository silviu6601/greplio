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

        foreach ($observation['ranking'] as $keyword => $scan) {
            if ($age('ranking', $scan['observed_at'] ?? null)) {
                $items[] = ['kind' => 'ranking', 'keyword' => $keyword, 'points' => count($scan['points']), 'estimated_usd' => round(count($scan['points']) * $units['map_point'], 4)];
            }
        }
        if ($age('demand', $observation['demand_at'] ?? null)) {
            $items[] = ['kind' => 'demand', 'keywords' => count($observation['demand']), 'estimated_usd' => $units['volume_batch']];
        }
        if ($age('profile', $observation['profile_at'] ?? null)) {
            $items[] = ['kind' => 'profile', 'estimated_usd' => $units['listing']];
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
