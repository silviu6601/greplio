<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class SettingsModule extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'settings';

    protected string $view = 'filament.dashboard.pages.settings-module';

    public function getTitle(): string
    {
        return __('Settings');
    }

    public function getSubheading(): ?string
    {
        return __('Configure team access, brand voice, AI replies, notifications, billing, and advanced tools.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Settings');
    }

    public function moduleDescription(): string
    {
        return __('Configure team access, brand voice, AI replies, notifications, billing, and advanced tools.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::settingsSections();
    }
}
