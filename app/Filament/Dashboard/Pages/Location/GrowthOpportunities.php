<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\WeeklySummary;
use App\Models\ProspectReport;
use App\Services\BusinessTwin\BusinessRecommendations;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/** The action plan. Answers, preparation and approval are the weekly manager's own. */
class GrowthOpportunities extends WeeklySummary
{
    #[Url]
    public ?int $opportunity = null;

    /** @return Collection<int, ProspectReport> */
    protected function reports(): Collection
    {
        return app(ContinuousIntelligenceService::class)->linkable($this->selectedLocation(), auth()->user());
    }

    /** @return Collection<int, array<string, mixed>> the same recommendations Home shows */
    public function recommendations(): Collection
    {
        return app(BusinessRecommendations::class)->open($this->selectedLocation());
    }

    public function emptyRecommendations(): string
    {
        return app(BusinessRecommendations::class)->unfinishedReview($this->selectedLocation()) ?? __('Nothing to suggest for your profile right now.');
    }

    public function decideRecommendation(int $id, string $decision): void
    {
        app(BusinessRecommendations::class)->decide($this->selectedLocation(), auth()->user(), $id, $decision);
        Notification::make()->title($decision === 'deferred' ? __('I will bring this back in two weeks.') : __('Understood. I will not suggest this again.'))->success()->send();
    }

    public function useReport(int $reportId): void
    {
        $location = $this->selectedLocation();
        abort_unless($this->canManage($location), 403);
        $report = $this->reports()->firstWhere('id', $reportId) ?? abort(404);
        app(ContinuousIntelligenceService::class)->link($location, $report);
        $this->runCycle();
    }

    /** Opens the exact opportunity a competitor gap pointed at. */
    public function openOpportunity(int $id): void
    {
        $this->mountTableAction('review', (string) $id);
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
