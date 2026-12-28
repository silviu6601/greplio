<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Services\ContinuousIntelligence\KeywordLifecycle;

class KeywordResearch extends LocationPage
{
    protected static ?string $slug = 'locations/{location}/keywords';

    protected string $view = 'filament.dashboard.location.keywords';

    public function getTitle(): string
    {
        return __('Keyword Research');
    }

    public function getSubheading(): ?string
    {
        return __('What people search for when they need a business like yours, and where you can be seen more.');
    }

    /** @return array<string, array<int, array<string, mixed>>> searches by what they need next */
    public function groups(): array
    {
        $observation = $this->observation();
        if ($observation === []) {
            return [];
        }
        $lifecycle = app(KeywordLifecycle::class);
        $demand = collect((array) ($observation['demand'] ?? []))->keyBy('keyword');
        $rows = collect($lifecycle->rows($observation))->keyBy('keyword');

        foreach ($demand as $keyword => $row) {
            if (! $rows->has($keyword)) {
                $rows[$keyword] = ['keyword' => $keyword, 'volume' => $row['volume'], ...$lifecycle->state([
                    'keyword' => $keyword, 'volume' => $row['volume'], 'confirmed' => ($row['group'] ?? null) !== 'confirm',
                    'demand_checked_at' => $observation['demand_at'] ?? null,
                ], $observation)];
            }
        }

        $group = fn (string $state): string => match ($state) {
            KeywordLifecycle::ACTIONABLE => 'weak',
            KeywordLifecycle::MONITORING => 'strong',
            KeywordLifecycle::NEEDS_CONFIRMATION => 'confirm',
            KeywordLifecycle::DISCOVERED => 'discovered',
            KeywordLifecycle::REJECTED => 'excluded',
            default => 'unmeasured',
        };

        return $rows->values()->map(fn (array $row): array => [
            ...$row,
            'trend' => $demand[$row['keyword']]['trend'] ?? null,
            'top3' => $demand[$row['keyword']]['top3'] ?? null,
            'points' => $demand[$row['keyword']]['total'] ?? null,
            'mapped' => isset($observation['ranking'][$row['keyword']]),
        ])->sortByDesc(fn (array $row): int => (int) ($row['volume'] ?? -1))->groupBy(fn (array $row): string => $group($row['state']))->map->values()->map->all()->all();
    }
}
