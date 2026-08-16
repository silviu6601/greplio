<?php

namespace App\Filament\Dashboard\Resources\SocialDestinations\Pages;

use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSocialDestination extends EditRecord
{
    protected static string $resource = SocialDestinationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
