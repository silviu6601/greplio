<?php

namespace App\Filament\Dashboard\Resources\LocationContentIdeas\Pages;

use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use Filament\Resources\Pages\EditRecord;

class EditLocationContentIdea extends EditRecord
{
    protected static string $resource = LocationContentIdeaResource::class;

    public function getHeading(): string
    {
        return __('Edit idea or source');
    }
}
