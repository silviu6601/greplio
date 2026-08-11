<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\HasPageHelp;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

class GreplioDocumentation extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'how_greplio_works';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Documentation';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.dashboard.pages.greplio-documentation';

    public static function getNavigationLabel(): string
    {
        return __('How Greplio Works');
    }

    public function getTitle(): string
    {
        return __('How Greplio Works');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Plain-language guidance for using Greplio day to day.'));
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            self::getUrl() => __('Documentation'),
            __('How Greplio Works'),
        ];
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
        ];
    }
}
