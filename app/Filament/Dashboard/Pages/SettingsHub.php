<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class SettingsHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 60;

    protected string $view = 'filament.dashboard.pages.settings-hub';

    public static function getNavigationLabel(): string
    {
        return __('Settings');
    }

    public function getTitle(): string
    {
        return __('Settings');
    }

    public function getSubheading(): ?string
    {
        return __('Configure team access, billing, brand voice, AI replies, notifications, and advanced tools.');
    }

    /**
     * @return array<int, array{title: string, links: array<int, array{label: string, description: string, url: string}>}>
     */
    public function sections(): array
    {
        return DashboardNavigation::settings();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
