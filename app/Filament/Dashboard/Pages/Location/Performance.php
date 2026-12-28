<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Services\ProfileOptimization\ProfileOpportunityService;

class Performance extends LocationPage
{
    public const FIGURES = ['views' => 'Times your profile was seen', 'calls' => 'Calls', 'website_clicks' => 'Website clicks', 'directions' => 'Direction requests'];

    protected static ?string $slug = 'locations/{location}/performance';

    protected string $view = 'filament.dashboard.location.performance';

    public function getTitle(): string
    {
        return __('Performance');
    }

    public function getSubheading(): ?string
    {
        return __('What Google reports customers did with your profile. These are actions, not sales.');
    }

    /**
     * One row per reported period, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function periods(): array
    {
        return $this->location()->profileSnapshots()->where('provider', 'bundle_social')->latest('captured_at')->limit(60)->get()
            ->map(fn ($snapshot): array => (array) data_get($snapshot->normalized, 'performance'))
            ->filter(fn (array $row): bool => $row !== [])
            ->unique(fn (array $row): string => $row['start'].'|'.$row['end'])
            ->take(12)->values()->all();
    }

    /** @return array<int, array<string, mixed>> the searches Google says led to this profile */
    public function searches(): array
    {
        $snapshot = app(ProfileOpportunityService::class)->snapshot($this->location());

        return array_slice((array) data_get($snapshot?->normalized, 'search_keywords', []), 0, 20);
    }
}
