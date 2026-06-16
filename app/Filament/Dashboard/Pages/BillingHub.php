<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class BillingHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.dashboard.pages.billing-hub';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('Billing');
    }

    public function getTitle(): string
    {
        return __('Billing');
    }

    public function getSubheading(): ?string
    {
        return __('Review billing records that are enabled for this workspace.');
    }

    /**
     * @return array<int, array{label: string, description: string, url: string}>
     */
    public function links(): array
    {
        return DashboardNavigation::billing();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true
            && DashboardNavigation::billing() !== [];
    }
}
