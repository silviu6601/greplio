<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets;

use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoSuggestion;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;

class LocationSeoActionQueueSummary extends Widget
{
    protected string $view = 'filament.dashboard.location-seo-suggestions.widgets.action-queue-summary';

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $query = LocationSeoSuggestion::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));

        $criticalFixes = (clone $query)->where('priority', 'critical')->whereNotIn('status', ['completed', 'dismissed'])->count();
        $readyToPublish = (clone $query)->whereIn('suggestion_type', ['google_post', 'photo', 'review_driven_content'])
            ->whereIn('status', ['suggested', 'planned'])->count();
        $needsVerification = (clone $query)->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'])
            ->whereIn('status', ['suggested', 'planned'])->count();
        $completed = (clone $query)->where('status', 'completed')->count();
        $totalActive = (clone $query)->whereIn('status', ['suggested', 'planned'])->count();

        return [
            'criticalFixes' => $criticalFixes,
            'readyToPublish' => $readyToPublish,
            'needsVerification' => $needsVerification,
            'completed' => $completed,
            'totalActive' => $totalActive,
        ];
    }

    public static function canView(): bool
    {
        return true;
    }
}
