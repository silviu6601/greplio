<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Services\ContinuousIntelligence\CompetitorProfiles;

class Competitors extends LocationPage
{
    protected static ?string $slug = 'locations/{location}/competitors';

    protected string $view = 'filament.dashboard.location.competitors';

    public function getTitle(): string
    {
        return __('Competitor Intelligence');
    }

    public function getSubheading(): ?string
    {
        return __('Businesses customers see when they could be seeing you.');
    }

    /** @return array<string, array<string, mixed>> */
    public function competitors(): array
    {
        return array_slice(app(CompetitorProfiles::class)->ranked((array) ($this->observation()['competitors'] ?? [])), 0, 10, true);
    }
}
