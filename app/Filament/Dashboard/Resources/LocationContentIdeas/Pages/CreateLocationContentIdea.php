<?php

namespace App\Filament\Dashboard\Resources\LocationContentIdeas\Pages;

use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateLocationContentIdea extends CreateRecord
{
    protected static string $resource = LocationContentIdeaResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }

    public function getHeading(): string
    {
        return __('Add idea or source');
    }
}
