<?php

namespace App\Filament\Dashboard\Pages\Location;

class BusinessProfile extends ProfileAreaPage
{
    protected const AREAS_SHOWN = ['description', 'regular_hours', 'special_hours', 'phone', 'website', 'links', 'address', 'service_area', 'attributes', 'accessibility'];

    protected static ?string $slug = 'locations/{location}/business-profile';

    public function getTitle(): string
    {
        return __('Business Profile');
    }

    public function getSubheading(): ?string
    {
        return __('The details customers see before they call, visit or book.');
    }
}
