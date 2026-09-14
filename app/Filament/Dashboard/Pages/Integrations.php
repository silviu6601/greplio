<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Filament\Dashboard\Resources\ReputationSourceLocations\ReputationSourceLocationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\CustomerDataConnection;
use App\Models\ReputationSourceLocation;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 24H.3 — one Settings destination over the two existing, distinct
 * connection models. The data models are NOT merged.
 */
class Integrations extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'customer_data_sources';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.integrations';

    public static function getNavigationLabel(): string
    {
        return __('Integrations');
    }

    public function getTitle(): string
    {
        return __('Integrations');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('External data and review services that feed Greplio.'));
    }

    public function customerDataSourceCount(): int
    {
        $tenant = Filament::getTenant();
        $tenantId = $tenant?->getKey();

        return $tenantId === null ? 0 : CustomerDataConnection::query()->where('tenant_id', $tenantId)->count();
    }

    public function reviewSourceCount(): int
    {
        $tenant = Filament::getTenant();
        $tenantId = $tenant?->getKey();

        return $tenantId === null ? 0 : ReputationSourceLocation::query()->where('tenant_id', $tenantId)->count();
    }

    public static function customerDataSourcesUrl(): string
    {
        return CustomerDataConnectionResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function reviewSourcesUrl(): string
    {
        return ReputationSourceLocationResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
