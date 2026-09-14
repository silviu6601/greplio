<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GreplioGoLiveState;
use App\Filament\Dashboard\Support\HasPageHelp;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 24H.3 — one Help destination: getting started, how Greplio works, and
 * the demo (lifecycle-aware: never pushed at established paying customers).
 */
class HelpAndSetup extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'how_greplio_works';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    protected static string|\UnitEnum|null $navigationGroup = 'Help';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.help-and-setup';

    public static function getNavigationLabel(): string
    {
        return __('Help & Setup');
    }

    public function getTitle(): string
    {
        return __('Help & Setup');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Set up Greplio, understand how it works, or explore a sample business.'));
    }

    public static function setupGuideUrl(): string
    {
        return SetupGreplio::getUrl([], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function documentationUrl(): string
    {
        return GreplioDocumentation::getUrl([], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function demoUrl(): string
    {
        return SalesDemo::getUrl([], true, 'dashboard', tenant: Filament::getTenant());
    }

    /**
     * Established paying customers are not pushed toward the sales demo.
     */
    public function showDemo(): bool
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return false;
        }

        if ((bool) $tenant->getAttribute('is_demo')) {
            return true;
        }

        return ! in_array($tenant->getAttribute('go_live_state'), [
            GreplioGoLiveState::LIVE,
            GreplioGoLiveState::LIVE_WITH_EXCEPTIONS,
        ], true);
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
