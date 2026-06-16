<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class LocationsHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.dashboard.pages.locations-hub';

    public static function getNavigationLabel(): string
    {
        return __('Locations');
    }

    public function getTitle(): string
    {
        return __('Locations');
    }

    public function getSubheading(): ?string
    {
        return __('Manage monitored locations, Google profile health, local SEO, and location tasks.');
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public function links(): array
    {
        return DashboardNavigation::locations();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
