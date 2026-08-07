<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Widgets;

use App\Services\Greplio\LocationSeoEventDraftQueueService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class EventOpportunityQueueSummary extends Widget
{
    protected string $view = 'filament.dashboard.location-seo-event-opportunities.widgets.queue-summary';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        $tenantId = Filament::getTenant()?->id;
        if ($tenantId === null) {
            return [
                'draftReady' => 0,
                'needsSourceCheck' => 0,
                'canGenerate' => 0,
                'hidden' => 0,
                'showing' => 0,
            ];
        }

        $summary = app(LocationSeoEventDraftQueueService::class)->summary($tenantId);

        return [
            'draftReady' => $summary['draft_ready'],
            'needsSourceCheck' => $summary['needs_source_check'],
            'canGenerate' => $summary['can_generate'],
            'hidden' => $summary['hidden'],
            'showing' => $summary['default_visible'],
            'defaultVisibleTotal' => $summary['default_visible_total'],
        ];
    }

    public static function canView(): bool
    {
        return true;
    }
}
