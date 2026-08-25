<?php

namespace App\Filament\Dashboard\Resources\LocationContentIdeas\Pages;

use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\HasGoogleContentSubNavigation;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListLocationContentIdeas extends ListRecords
{
    use HasPageHelp;
    use HasGoogleContentSubNavigation;

    protected string $pageHelpKey = 'location_content_ideas';

    protected static string $resource = LocationContentIdeaResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Give Greplio accurate business information, photos and ideas it can use to prepare Google content.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->googleContentSubNavigation('sources'),
            CreateAction::make()
                ->label(__('Add idea or source')),
            Action::make('businessFacts')
                ->label(__('Business facts'))
                ->icon('heroicon-o-clipboard-document-list')
                ->url(LocationGrowthPlanResource::getUrl('index'))
                ->openUrlInNewTab(false),
        ];
    }
}
