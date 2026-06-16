<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class ReviewsHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.reviews-hub';

    public static function getNavigationLabel(): string
    {
        return __('Reviews');
    }

    public function getTitle(): string
    {
        return __('Reviews');
    }

    public function getSubheading(): ?string
    {
        return __('Manage reviews, risks, reportable content, and AI reply drafts.');
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public function links(): array
    {
        return DashboardNavigation::reviews();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
