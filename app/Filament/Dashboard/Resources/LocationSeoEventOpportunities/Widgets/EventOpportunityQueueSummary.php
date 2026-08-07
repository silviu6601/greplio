<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Widgets;

use App\Services\Greplio\LocationSeoEventOpportunityQueueService;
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
                'readyEvents' => 0, 'reviewDrafts' => 0, 'eventSources' => 0,
                'hidden' => 0, 'actionQueue' => 0, 'drafts' => 0,
                'draftsNeedingSourceCheck' => 0, 'canGenerateDraft' => 0,
            ];
        }

        $summary = app(LocationSeoEventOpportunityQueueService::class)->summary($tenantId);

        return [
            'readyEvents' => $summary['ready_events'],
            'reviewDrafts' => $summary['review_drafts'],
            'eventSources' => $summary['event_sources'],
            'hidden' => $summary['hidden'],
            'actionQueue' => $summary['action_queue'],
            'drafts' => $summary['drafts'],
            'draftsNeedingSourceCheck' => $summary['drafts_needing_source_check'],
            'canGenerateDraft' => $summary['can_generate_draft'],
        ];
    }

    public static function canView(): bool
    {
        return true;
    }
}
