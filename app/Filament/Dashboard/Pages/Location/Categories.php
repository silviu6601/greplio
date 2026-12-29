<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\Concerns\ListsProfileLines;
use Filament\Tables\Contracts\HasTable;

class Categories extends ProfileAreaPage implements HasTable
{
    use ListsProfileLines;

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
