<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks\Pages;

use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Services\Greplio\ReputationTaskService;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditReputationTask extends EditRecord
{
    protected static string $resource = ReputationTaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(ReputationTaskService::class)->updateTask(Filament::getTenant(), $record, $data, auth()->user());
    }
}
