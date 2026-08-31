<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\GrowthAndIssuesSummaryService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 6A — read-only "Growth & Issues" page.
 *
 * One coherent customer surface for Review Growth, Active Issues, Actions,
 * and Outcomes. Pure database reads: zero provider calls, zero AI calls,
 * zero writes on render.
 */
class GrowthAndIssues extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'growth_and_issues';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Growth Assets';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.growth-and-issues';

    public static function getNavigationLabel(): string
    {
        return __('Growth & Issues');
    }

    public function getTitle(): string
    {
        return __('Growth & Issues');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Review growth, recurring customer issues, prepared actions, and what changed afterward.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return ['empty' => true];
        }

        return app(GrowthAndIssuesSummaryService::class)->summaryFor($tenant, $user);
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
