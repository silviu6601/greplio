<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ReviewsModule extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'reviews-module';

    protected string $view = 'filament.dashboard.pages.reviews-module';

    public function getTitle(): string
    {
        return __('Reviews');
    }

    public function getSubheading(): ?string
    {
        return __('Manage reviews, risks, reportable content, and AI reply drafts.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Reviews');
    }

    public function moduleDescription(): string
    {
        return __('Manage reviews, risks, reportable content, and AI reply drafts.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::reviewsSections();
    }
}
