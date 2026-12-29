<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\BusinessManager\ServiceIdentity;

/**
 * Where each search found since the report stands, from discovery to monitoring, and which of
 * them may be measured next. Derived from the observation; nothing here buys anything.
 */
class KeywordLifecycle
{
    public const DISCOVERED = 'discovered';

    public const NEEDS_CONFIRMATION = 'requires_confirmation';

    public const REJECTED = 'rejected';

    public const AWAITING_DEMAND = 'awaiting_demand';

    public const AWAITING_MAP = 'awaiting_map';

    public const DEMAND_UNAVAILABLE = 'demand_unavailable';

    public const MAP_UNAVAILABLE = 'map_unavailable';

    public const MEASURED = 'measured';

    public const ACTIONABLE = 'actionable';

    public const MONITORING = 'monitoring';

    public function __construct(private readonly SearchQuality $quality) {}

    /**
     * Searches found since the report, plus report searches the owner has since confirmed.
     *
     * @param  array<string, mixed>  $observation
     * @return array<int, array{keyword: string, state: string, reason: ?string, intent: string, volume: ?int}>
     */
    public function rows(array $observation): array
    {
        $rows = collect((array) ($observation['discovered'] ?? []))->keyBy('keyword');

        foreach ((array) ($observation['demand'] ?? []) as $demand) {
            if (($demand['group'] ?? null) === 'confirm' && ! $rows->has($demand['keyword']) && $this->answered($observation, 'confirmed', $demand['keyword'])) {
                $rows[$demand['keyword']] = [...$demand, 'confirmed' => true];
            }
        }

        $found = $rows->values()->map(fn (array $row): array => [
            'keyword' => (string) $row['keyword'],
            ...$this->state($row, $observation),
            'intent' => $this->quality->intent((string) $row['keyword'], $observation),
            'volume' => $row['volume'] ?? null,
        ])->all();

        foreach ((array) ($observation['rejected'] ?? []) as $keyword) {
            $found[] = ['keyword' => (string) $keyword, 'state' => self::REJECTED, 'reason' => 'Not a search for a business like yours.',
                'intent' => $this->quality->intent((string) $keyword, $observation), 'volume' => null];
        }

        return $found;
    }

    /** @return array{state: string, reason: ?string} */
    public function state(array $row, array $observation): array
    {
        $keyword = (string) $row['keyword'];
        $make = fn (string $state, ?string $reason = null): array => ['state' => $state, 'reason' => $reason];

        if ($held = $this->hold($row, $observation)) {
            return $held;
        }
        if ($scan = $observation['ranking'][$keyword] ?? null) {
            $points = array_filter($scan['points'], fn (array $p): bool => ($p['status'] ?? null) !== 'provider_failure');
            $top = count(array_filter($points, fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3));

            return match (true) {
                $points === [] => $make(self::MAP_UNAVAILABLE, 'The map measurement did not return usable points.'),
                $top / count($points) >= config('continuous_intelligence.rules.strength_top3_share') => $make(self::MONITORING),
                default => $make(self::ACTIONABLE),
            };
        }
        if (($row['volume'] ?? null) === null) {
            return blank($row['demand_checked_at'] ?? null)
                ? $make(self::AWAITING_DEMAND)
                : $make(self::DEMAND_UNAVAILABLE, 'No search volume was returned; this is not zero demand.');
        }
        if ((int) $row['volume'] < (int) config('continuous_intelligence.rules.map_minimum_volume')) {
            return $make(self::MEASURED, 'Measured demand is below the map measurement threshold.');
        }

        return $make(self::AWAITING_MAP);
    }

    /** Why this search must not be used for a new or recurring measurement. */
    private function hold(array $row, array $observation): ?array
    {
        $keyword = (string) $row['keyword'];
        $make = fn (string $state, ?string $reason = null): array => ['state' => $state, 'reason' => $reason];

        if ($this->answered($observation, 'declined', $keyword) || app(OpportunityCandidates::class)->declined($keyword, $observation)) {
            return $make(self::REJECTED, 'You told me you do not offer it.');
        }
        if ($this->quality->of($keyword, $observation) === SearchQuality::REJECTED) {
            return $make(self::REJECTED, 'Not a search for a business like yours.');
        }
        if ($doubt = $this->quality->ambiguity($keyword, $observation)) {
            return $make(self::DISCOVERED, $doubt);
        }
        if (($row['quality'] ?? SearchQuality::CREDIBLE) !== SearchQuality::CREDIBLE) {
            return $make(self::DISCOVERED, 'I am not sure customers search this way.');
        }
        if (($observation['business']['operating']['eligible'] ?? true) === false) {
            return $make(self::NEEDS_CONFIRMATION, 'Waiting until you confirm the business is open.');
        }
        if (($waiting = app(OpportunityCandidates::class)->waitingOn($keyword, $observation)) !== []) {
            return $make(self::NEEDS_CONFIRMATION, 'Tell me whether you offer '.implode(', ', $waiting).'.');
        }
        if (($row['group'] ?? null) !== 'customer' && ! ($row['confirmed'] ?? false) && ! $this->answered($observation, 'confirmed', $keyword)) {
            return $make(self::NEEDS_CONFIRMATION);
        }

        return null;
    }

    /** @return array<int, string> The same eligibility rules apply to the recurring demand batch. */
    public function refreshableDemand(array $observation): array
    {
        $rows = collect((array) ($observation['demand'] ?? []))->keyBy('keyword');
        foreach ((array) ($observation['discovered'] ?? []) as $row) {
            $rows[$row['keyword']] = [...(array) $rows->get($row['keyword']), ...$row];
        }

        return $rows->filter(fn (array $row): bool => $this->hold($row, $observation) === null)->pluck('keyword')->values()->all();
    }

    /** @return array<int, string> */
    public function awaitingDemand(array $observation): array
    {
        return array_column(array_filter($this->rows($observation), fn (array $r): bool => $r['state'] === self::AWAITING_DEMAND), 'keyword');
    }

    /** @return array<int, string> Most searched first, within the number of new searches that may be tracked. */
    public function awaitingMap(array $observation): array
    {
        $rows = $this->rows($observation);
        $tracked = count(array_filter($rows, fn (array $r): bool => in_array($r['state'], [self::ACTIONABLE, self::MONITORING], true)));
        $room = max(0, (int) config('continuous_intelligence.limits.tracked_new') - $tracked);
        $waiting = collect($rows)->where('state', self::AWAITING_MAP)->sortByDesc('volume')->pluck('keyword')->all();

        return array_slice($waiting, 0, min($room, (int) config('continuous_intelligence.limits.new_measurements')));
    }

    private function answered(array $observation, string $answer, string $keyword): bool
    {
        $keyword = ServiceIdentity::canonical($keyword);

        return collect((array) ($observation[$answer] ?? []))->contains(fn (string $s): bool => ServiceIdentity::canonical($s) === $keyword);
    }
}
