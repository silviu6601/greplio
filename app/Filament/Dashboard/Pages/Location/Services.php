<?php

namespace App\Filament\Dashboard\Pages\Location;

class Services extends ProfileAreaPage
{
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
