<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use Filament\Resources\Pages\ListRecords;

class ListReviews extends ListRecords
{
    protected static string $resource = ReviewResource::class;

    public function getSubheading(): ?string
    {
        return __('Monitor imported reviews and see which ones need a reply, review, or follow-up.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
