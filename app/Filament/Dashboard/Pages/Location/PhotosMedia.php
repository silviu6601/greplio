<?php

namespace App\Filament\Dashboard\Pages\Location;

class PhotosMedia extends ProfileAreaPage
{
    protected const AREAS_SHOWN = ['photos'];

    protected static ?string $slug = 'locations/{location}/photos';

    public function getTitle(): string
    {
        return __('Photos & Media');
    }

    public function getSubheading(): ?string
    {
        return __('Real, recent photos show customers what to expect.');
    }
}
