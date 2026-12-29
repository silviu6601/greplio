<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\Concerns\ListsProfileLines;
use Filament\Tables\Contracts\HasTable;

class Services extends ProfileAreaPage implements HasTable
{
    use ListsProfileLines;

    protected const AREAS_SHOWN = ['services'];

    protected static ?string $slug = 'locations/{location}/services';

    public function getTitle(): string
    {
        return __('Services');
    }

    public function getSubheading(): ?string
    {
        return __('What you do for customers, in the words they search for.');
    }
}
