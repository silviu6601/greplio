<?php

namespace App\Filament\Dashboard\Resources\LocationContentIdeas\Pages;

use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListLocationContentIdeas extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'location_content_ideas';

    protected static string $resource = LocationContentIdeaResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Tell Greplio what is happening at your business and what it can safely use when preparing Google content.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Add idea or source')),
        ];
    }
}
