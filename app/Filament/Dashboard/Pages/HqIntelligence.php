<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 7A — read-only HQ Intelligence page.
 *
 * One multi-location executive surface: portfolio status, priority
 * locations, cross-location issues, peer benchmarks, review growth, and
 * proof of value. Pure database reads: zero provider calls, zero AI calls,
 * zero writes on render.
 */
class HqIntelligence extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'hq_intelligence';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    /** Step 24H.3 — portfolio intelligence now lives inside Reports (multi-location). */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Portfolio';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.hq-intelligence';

    public static function getNavigationLabel(): string
    {
        return __('HQ Intelligence');
    }

    public function getTitle(): string
    {
        return __('HQ Intelligence');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Across all locations: what needs attention, what is improving, what changed after actions, and what to focus on this week.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function intelligence(string $period = '30d'): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return ['total_locations' => 0, 'locations' => []];
        }

        return app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $user, $period);
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return Filament::getTenant() !== null
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    /**
     * Step 24A.1 — portfolio navigation is only offered to multi-location
     * customers; single-location customers keep the dashboard-native view.
     */
    public static function shouldRegisterNavigation(): bool
    {
        // Step 24H.3 — portfolio intelligence is contextual inside Reports.
        return false;
    }

    /**
     * @return array<int, int>
     */
    private static function accessibleLocationIds(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return [];
        }

        return app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();
    }
}
