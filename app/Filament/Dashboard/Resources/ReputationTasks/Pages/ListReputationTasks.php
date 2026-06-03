<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks\Pages;

use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReputationTasks extends ListRecords
{
    protected static string $resource = ReputationTaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
