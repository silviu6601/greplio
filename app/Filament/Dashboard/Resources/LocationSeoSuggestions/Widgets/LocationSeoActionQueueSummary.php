<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets;

use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoSuggestion;
use Carbon\Carbon;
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
        $baseQuery = LocationSeoSuggestion::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));

        $activeQuery = (clone $baseQuery)->whereIn('status', ['suggested', 'planned']);
        $totalActive = $activeQuery->count();

        // Use latest run for queue counts
        $maxDate = (clone $activeQuery)->max('generated_at');
        $latestQuery = $maxDate !== null
            ? (clone $activeQuery)->whereDate('generated_at', '>=', Carbon::parse($maxDate)->startOfDay())
            : $activeQuery;

        // Best next actions count: estimated as unique location×action_group pairs
        $bestNextCount = (clone $latestQuery)
            ->selectRaw('count(distinct concat(location_id, "-", case
                when suggestion_type = ? then 1
                when suggestion_type in (?, ?) then 2
                when suggestion_type in (?, ?, ?, ?, ?) then 3
                when suggestion_type = ? then 4
                else 5
            end)) as c', ['profile_optimization', 'google_post', 'review_driven_content', 'seasonal_content', 'local_event_content', 'offer', 'event', 'product_service', 'photo'])
            ->value('c');

        $criticalFixes = (clone $latestQuery)->where('priority', 'critical')->count();
        $readyToPublish = (clone $latestQuery)
            ->whereIn('suggestion_type', ['google_post', 'photo', 'review_driven_content'])->count();
        $needsVerification = (clone $latestQuery)
            ->where(function (Builder $q): void {
                $q->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service']);
            })->count();
        $completed = (clone $baseQuery)->where('status', 'completed')->count();

        return [
            'bestNextCount' => $bestNextCount,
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
