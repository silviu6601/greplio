<?php

namespace App\Filament\Dashboard\Resources\ReputationSourceLocations\Pages;

use App\Filament\Dashboard\Resources\ReputationSourceLocations\ReputationSourceLocationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListReputationSourceLocations extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'review_sources';

    protected static string $resource = ReputationSourceLocationResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('External review sources add reputation intelligence. They remain read-only in V1 — Google stays the primary action channel.'));
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
