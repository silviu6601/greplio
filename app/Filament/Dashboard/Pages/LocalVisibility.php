<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 4A.2 — read-only Local Visibility page.
 *
 * Shows measured local-search observations from BOTH canonical origins
 * (near your location and market reference), never "exact ranking" and
 * never a combined visibility score. Pure database reads: zero provider
 * calls, zero AI calls, zero writes on render.
 */
class LocalVisibility extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'local_visibility';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Locations';

    protected static ?int $navigationSort = 25;

    protected string $view = 'filament.dashboard.pages.local-visibility';

    public static function getNavigationLabel(): string
    {
        return __('Local Visibility');
    }

    public function getTitle(): string
    {
        return __('Local Visibility');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Where your locations appear in sampled local Google searches near your business area.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || auth()->user() === null) {
            return [
                'measured' => false,
                'locations_measured' => 0,
                'locations_total' => 0,
                'tracked_searches' => 0,
                'found_searches' => 0,
                'average_observed_position' => null,
                'near_premises_tracked' => 0,
                'near_premises_found' => 0,
                'near_premises_avg_position' => null,
                'market_reference_tracked' => 0,
                'market_reference_found' => 0,
                'market_reference_avg_position' => null,
                'rows' => [],
                'competitors' => [],
                'tracked_terms_by_location' => [],
                'manager' => [
                    'decisions' => [],
                    'locations_with_sufficient_data' => 0,
                    'weekly_enabled' => false,
                    'empty' => true,
                ],
            ];
        }

        return app(LocalVisibilitySummaryService::class)->summary($tenant, auth()->user());
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return Filament::getTenant() !== null
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }
}
