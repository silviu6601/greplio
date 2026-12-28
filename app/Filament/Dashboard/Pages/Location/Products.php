<?php

namespace App\Filament\Dashboard\Pages\Location;

class Products extends ProfileAreaPage
{
    protected const AREAS_SHOWN = ['products'];

    protected static ?string $slug = 'locations/{location}/products';

    public function getTitle(): string
    {
        return __('Products');
    }

    public function getSubheading(): ?string
    {
        return __('What you sell, so customers can choose before they arrive.');
    }
}
