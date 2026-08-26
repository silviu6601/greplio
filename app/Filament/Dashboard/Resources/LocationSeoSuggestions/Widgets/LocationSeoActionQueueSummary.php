<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets;

use App\Services\Greplio\LocationSeoSuggestionQueueService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class LocationSeoActionQueueSummary extends Widget
{
    protected string $view = 'filament.dashboard.location-seo-suggestions.widgets.action-queue-summary';

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        $tenantId = $tenant?->id;

        $counts = $tenantId !== null
            ? app(LocationSeoSuggestionQueueService::class)->customerCounts($tenantId, $user, $tenant)
            : ['best' => 0, 'post_ideas' => 0, 'verify_first' => 0, 'profile_improvements' => 0];

        return [
            'best' => $counts['best'],
            'postIdeas' => $counts['post_ideas'],
            'verifyFirst' => $counts['verify_first'],
            'profileImprovements' => $counts['profile_improvements'],
        ];
    }

    public static function canView(): bool
    {
        return true;
    }
}
