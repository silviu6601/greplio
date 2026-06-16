<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class ReviewGrowthHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.dashboard.pages.review-growth-hub';

    public static function getNavigationLabel(): string
    {
        return __('Review Growth');
    }

    public function getTitle(): string
    {
        return __('Review Growth');
    }

    public function getSubheading(): ?string
    {
        return __('Create assets and campaigns that ask customers for honest feedback.');
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public function links(): array
    {
        return DashboardNavigation::reviewGrowth();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
