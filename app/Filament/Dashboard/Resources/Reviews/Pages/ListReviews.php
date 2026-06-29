<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use Filament\Resources\Pages\ListRecords;

class ListReviews extends ListRecords
{
    protected static string $resource = ReviewResource::class;

    public function getSubheading(): ?string
    {
        return __('Monitor imported reviews and use SEO-optimized suggested replies before posting manually.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
