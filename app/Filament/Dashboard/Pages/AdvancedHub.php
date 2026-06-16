<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class AdvancedHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 70;

    protected string $view = 'filament.dashboard.pages.advanced-hub';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Advanced');
    }

    public function getTitle(): string
    {
        return __('Advanced');
    }

    public function getSubheading(): ?string
    {
        return __('Support and debug tools for sync and monitoring diagnostics.');
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public function links(): array
    {
        return DashboardNavigation::advanced();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true
            && DashboardNavigation::advanced() !== [];
    }
}
