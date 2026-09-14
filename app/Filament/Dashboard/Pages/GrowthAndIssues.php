<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GrowthAndIssuesSummaryService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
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

    /** Step 24H.3 — outcomes now live inside the Reports destination. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Growth';

    protected static ?int $navigationSort = 50;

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

    /**
     * Step 17A — bounded longitudinal outcome history for the visible
     * locations. Persisted canonical data only; no provider/AI calls.
     *
     * @return array<string, mixed>
     */
    public function outcomeHistory(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if ($tenant === null || $user === null) {
            return ['issues' => [], 'actions' => []];
        }

        $locationIds = app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
        $outcomes = app(GreplioOutcomeIntelligenceService::class);

        return [
            'issues' => $outcomes->issueStability($tenant, $locationIds, '90d')['issues'],
            'actions' => $outcomes->actionOutcomes($tenant, $locationIds, '90d')['associations'],
            'causality' => 'not_claimed',
        ];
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
