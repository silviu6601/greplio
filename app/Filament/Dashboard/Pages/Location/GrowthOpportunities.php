<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\WeeklySummary;

/** The action plan. Answers, preparation and approval are the weekly manager's own. */
class GrowthOpportunities extends WeeklySummary
{
    protected static ?string $slug = 'locations/{location}/opportunities';

    protected string $view = 'filament.dashboard.location.opportunities';

    public function getTitle(): string
    {
        return __('Growth Opportunities');
    }

    public function getSubheading(): ?string
    {
        return __('What could help you attract more customers, what I will prepare and what needs your answer.');
    }
}
