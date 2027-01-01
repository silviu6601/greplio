<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\Concerns\ListsProfileLines;
use App\Models\GrowthOpportunity;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\Prospects\GrowthOpportunityEngine;
use App\Services\WeeklyManager\WeeklyManagerService;
use Filament\Notifications\Notification;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\Collection;

class Categories extends ProfileAreaPage implements HasTable
{
    use ListsProfileLines;

    protected const AREAS_SHOWN = ['primary_category', 'additional_categories'];

    protected static ?string $slug = 'locations/{location}/categories';

    public function getTitle(): string
    {
        return __('Categories');
    }

    public function getSubheading(): ?string
    {
        return __('Categories decide which searches Google can show you for.');
    }

    /** Category questions from the same records Growth Opportunities shows. */
    public function categoryQuestions(): Collection
    {
        $location = $this->selectedLocation();

        return GrowthOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $this->locationId)
            ->where('type', GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE)
            ->whereNull('superseded_at')
            ->whereNotIn('lifecycle_state', ['confirmed', 'declined', 'completed'])
            ->get()
            ->filter(fn (GrowthOpportunity $row): bool => data_get($row->evidence, 'source') === 'category')
            ->values();
    }

    public function confirmCategory(int $id): void
    {
        $this->answerCategory($id, 'yes');
    }

    public function declineCategory(int $id): void
    {
        $this->answerCategory($id, 'no');
    }

    private function answerCategory(int $id, string $decision): void
    {
        $location = $this->selectedLocation();
        abort_unless($this->canManageLocation($location), 403);
        $service = app(ContinuousIntelligenceService::class);
        $service->answer($location, auth()->user(), $id, $decision);
        app(WeeklyManagerService::class)->run($location, 'manual');
        Notification::make()->title($decision === 'yes' ? __('Saved. This category will be prepared for review.') : __('Understood. I will not suggest this category again.'))->success()->send();
    }
}
