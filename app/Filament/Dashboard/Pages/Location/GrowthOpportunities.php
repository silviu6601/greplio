<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\WeeklySummary;
use App\Models\ProspectReport;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use Illuminate\Support\Collection;

/** The action plan. Answers, preparation and approval are the weekly manager's own. */
class GrowthOpportunities extends WeeklySummary
{
    /** @return Collection<int, ProspectReport> */
    protected function reports(): Collection
    {
        return app(ContinuousIntelligenceService::class)->linkable($this->selectedLocation(), auth()->user());
    }

    public function useReport(int $reportId): void
    {
        $location = $this->selectedLocation();
        abort_unless($this->canManage($location), 403);
        $report = $this->reports()->firstWhere('id', $reportId) ?? abort(404);
        app(ContinuousIntelligenceService::class)->link($location, $report);
        $this->runCycle();
    }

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
