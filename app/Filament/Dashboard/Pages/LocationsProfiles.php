<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class LocationsProfiles extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'locations-profiles';

    protected string $view = 'filament.dashboard.pages.locations-profiles';

    public function getTitle(): string
    {
        return __('Locations & Profiles');
    }

    public function getSubheading(): ?string
    {
        return __('Manage locations, Google profile health, SEO suggestions, and growth plans.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Locations & Profiles');
    }

    public function moduleDescription(): string
    {
        return __('Manage locations, Google profile health, SEO suggestions, and growth plans.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::locationsProfilesSections();
    }
}
