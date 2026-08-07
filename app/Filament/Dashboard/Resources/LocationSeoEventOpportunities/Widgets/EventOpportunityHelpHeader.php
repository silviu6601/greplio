<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Widgets;

use Filament\Widgets\Widget;

class EventOpportunityHelpHeader extends Widget
{
    protected string $view = 'filament.dashboard.location-seo-event-opportunities.widgets.help-header';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return true;
    }
}
