<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks\Pages;

use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReputationTasks extends ListRecords
{
    protected static string $resource = ReputationTaskResource::class;

    public function getSubheading(): ?string
    {
        return __('Assign and track reputation, review, and Google profile tasks for your team.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
