<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Widgets;

use App\Services\Greplio\LocationSeoEventOpportunityQueueService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class EventOpportunityQueueSummary extends Widget
{
    protected string $view = 'filament.dashboard.location-seo-event-opportunities.widgets.queue-summary';

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenantId = Filament::getTenant()?->id;
        if ($tenantId === null) {
            return [
                'useThis' => 0, 'checkFirst' => 0, 'hiddenFromQueue' => 0,
                'drafts' => 0, 'curatedQueue' => 0,
            ];
        }

        $summary = app(LocationSeoEventOpportunityQueueService::class)->summary($tenantId);

        return [
            'useThis' => $summary['use_this'],
            'checkFirst' => $summary['check_first'],
            'hiddenFromQueue' => $summary['hidden_from_queue'],
            'drafts' => $summary['drafts'],
            'curatedQueue' => $summary['curated_queue'],
        ];
    }

    public static function canView(): bool
    {
        return true;
    }
}
