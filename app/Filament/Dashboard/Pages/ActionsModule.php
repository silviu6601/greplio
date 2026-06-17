<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\DashboardNavigation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ActionsModule extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'actions';

    protected string $view = 'filament.dashboard.pages.actions-module';

    public function getTitle(): string
    {
        return __('Actions');
    }

    public function getSubheading(): ?string
    {
        return __('Track staff tasks, alerts, and notification activity.');
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    public static function getNavigationLabel(): string
    {
        return __('Actions');
    }

    public function moduleDescription(): string
    {
        return __('Track staff tasks, alerts, and notification activity.');
    }

    public function moduleSections(): array
    {
        return DashboardNavigation::actionsSections();
    }
}
