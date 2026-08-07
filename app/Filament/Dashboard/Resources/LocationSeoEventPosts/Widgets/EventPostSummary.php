<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPosts\Widgets;

use App\Filament\Dashboard\Resources\LocationSeoEventPosts\LocationSeoEventPostResource;
use Filament\Widgets\Widget;

class EventPostSummary extends Widget
{
    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.dashboard.location-seo-event-posts.summary';

    protected function getViewData(): array
    {
        return LocationSeoEventPostResource::summaryCounts();
    }
}
