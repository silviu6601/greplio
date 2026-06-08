<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestTemplates\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestTemplates extends ListRecords
{
    protected static string $resource = ReviewRequestTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
