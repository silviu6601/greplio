<?php

namespace App\Services\ContinuousIntelligence;

use Illuminate\Support\Carbon;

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

    private ?string $since = null;

    /**
     * @param  array<int, string>  $keywords
     * @param  ?string  $since  when this approved run first bought something; what it has read since is not bought again
     */
    public function grant(string $business, array $keywords, int $competitors, ?string $since = null): void
    {
        [$this->business, $this->keywords, $this->competitors, $this->since] = [$business, $keywords, $competitors, $since];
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
        $collected = fn (?string $at): bool => $this->since !== null && $at !== null && Carbon::parse($at)->gte(Carbon::parse($this->since));

        $eligible = app(KeywordLifecycle::class)->refreshableDemand($observation);
        foreach ($this->keywords as $keyword) {
            if (! in_array($keyword, $eligible, true)) {
                continue;
            }
            $points = count($observation['ranking'][$keyword]['points'] ?? []);
            if ($points > 0 && ! $collected($observation['ranking'][$keyword]['observed_at'] ?? null)) {
                $items[] = ['kind' => 'ranking', 'keyword' => $keyword, 'points' => $points, 'estimated_usd' => round($points * $units['map_point'], 4)];
            }
        }
        if (! $collected($observation['profile_at'] ?? null)) {
            $items[] = ['kind' => 'profile', 'estimated_usd' => $units['listing']];
        }

        foreach (array_slice((array) ($observation['competitors'] ?? []), 0, $this->competitors, true) as $id => $competitor) {
            $base = ['place_id' => $id, 'name' => $competitor['name']];
            if (! $collected($competitor['sources']['hours']['at'] ?? null)) {
                $items[] = ['kind' => 'competitor_listing', ...$base, 'estimated_usd' => $units['listing']];
            }
            if (! $collected($competitor['sources']['posts']['at'] ?? null)) {
                $items[] = ['kind' => 'competitor_posts', ...$base, 'estimated_usd' => $units['posts']];
            }
        }

        return $items;
    }
}
