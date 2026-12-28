<?php

namespace App\Filament\Dashboard\Pages\Location;

class Categories extends ProfileAreaPage
{
    protected const AREAS_SHOWN = ['primary_category', 'additional_categories'];

    protected static ?string $slug = 'locations/{location}/categories';

    public function getTitle(): string
    {
        return __('Categories');
    }

    public function getSubheading(): ?string
    {
        return __('Categories decide which searches Google can show you for.');
    }
}
