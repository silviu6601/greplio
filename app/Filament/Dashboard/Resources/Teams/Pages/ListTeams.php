<?php

namespace App\Filament\Dashboard\Resources\Teams\Pages;

use App\Filament\Dashboard\Resources\Teams\TeamResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTeams extends ListRecords
{
    protected static string $resource = TeamResource::class;

    public function getSubheading(): ?string
    {
        return __('Group users for team-based access and collaboration.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
