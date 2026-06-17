<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ReviewGrowth extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'review-growth';

    protected string $view = 'filament.dashboard.pages.review-growth';

    public function getTitle(): string
    {
        return __('Review Growth');
    }

    public function getSubheading(): ?string
    {
        return __('Get more honest Google reviews with QR assets and safe request workflows.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Growth');
    }

    public function moduleDescription(): string
    {
        return __('Get more honest Google reviews with QR assets and safe request workflows.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::reviewGrowthSections();
    }
}
