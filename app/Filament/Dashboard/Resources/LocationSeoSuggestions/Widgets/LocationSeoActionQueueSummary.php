<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets;

use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use Carbon\Carbon;
use Filament\Facades\Filament;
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

        $maxDate = (clone $activeQuery)->max('generated_at');
        $latestQuery = $maxDate !== null
            ? (clone $activeQuery)->whereDate('generated_at', '>=', Carbon::parse($maxDate)->startOfDay())
            : $activeQuery;

        // Curated queue counts
        $tenantId = Filament::getTenant()?->id;
        $queueIds = $tenantId !== null
            ? app(LocationSeoSuggestionQueueService::class)->getDefaultQueueIds($tenantId, true)
            : [];

        $queueSuggestions = $queueIds !== []
            ? LocationSeoSuggestion::query()->whereIn('id', $queueIds)->get()
            : collect();

        $bestNextCount = count($queueIds);
        $criticalFixes = $queueSuggestions->where('priority', 'critical')->count();
        $readyToPublish = $queueSuggestions->whereIn('suggestion_type', ['google_post', 'review_driven_content', 'photo'])->count();
        $needsVerification = $queueSuggestions->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'])->count();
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
