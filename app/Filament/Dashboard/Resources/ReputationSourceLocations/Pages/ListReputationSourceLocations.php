<?php

namespace App\Filament\Dashboard\Resources\ReputationSourceLocations\Pages;

use App\Filament\Dashboard\Resources\ReputationSourceLocations\ReputationSourceLocationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReputationSourceLocations extends ListRecords
{
    protected static string $resource = ReputationSourceLocationResource::class;

    public function getSubheading(): ?string
    {
        return __('External review sources add reputation intelligence. They remain read-only in V1 — Google stays the primary action channel.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
