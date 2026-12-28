<?php

namespace App\Services\ContinuousIntelligence;

/**
 * One owner-approved collection for one business, held in this process only. The planner then
 * renews exactly these requests, stale or not, and nothing else. Spending controls still apply.
 */
class CollectionAuthorization
{
    private ?string $business = null;

    /** @var array<int, string> */
    private array $keywords = [];

    private int $competitors = 0;

    /** @param  array<int, string>  $keywords */
    public function grant(string $business, array $keywords, int $competitors): void
    {
        [$this->business, $this->keywords, $this->competitors] = [$business, $keywords, $competitors];
    }

    public function revoke(): void
    {
        $this->business = null;
    }

    public function covers(string $business): bool
    {
        return $this->business === $business;
    }

    /**
     * @param  array<string, mixed>  $observation
     * @return array<int, array<string, mixed>>
     */
    public function items(array $observation): array
    {
        $units = config('continuous_intelligence.unit_usd');
        $items = [];

        foreach ($this->keywords as $keyword) {
            $points = count($observation['ranking'][$keyword]['points'] ?? []);
            if ($points > 0) {
                $items[] = ['kind' => 'ranking', 'keyword' => $keyword, 'points' => $points, 'estimated_usd' => round($points * $units['map_point'], 4)];
            }
        }
        $items[] = ['kind' => 'profile', 'estimated_usd' => $units['listing']];

        foreach (array_slice((array) ($observation['competitors'] ?? []), 0, $this->competitors, true) as $id => $competitor) {
            $base = ['place_id' => $id, 'name' => $competitor['name']];
            $items[] = ['kind' => 'competitor_listing', ...$base, 'estimated_usd' => $units['listing']];
            $items[] = ['kind' => 'competitor_posts', ...$base, 'estimated_usd' => $units['posts']];
        }

        return $items;
    }
}
