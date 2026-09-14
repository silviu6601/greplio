<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSuccessLoopService;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSummaryService;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Step 22A — one persisted customer-success surface: weekly brief +
 * first-month summary. Renders canonical weekly_reports rows only; never
 * regenerates on render (0 AI/provider calls).
 */
class CustomerSummary extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'customer_summary';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    /** Step 24H.3 — weekly brief now lives inside the Reports destination. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.customer-summary';

    public static function getNavigationLabel(): string
    {
        return __('Your Summary');
    }

    public function getTitle(): string
    {
        return __('Your Summary');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('What changed, what Greplio prepared, what needs you, and what happened after actions.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryState(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        if (! $tenant instanceof Tenant || ! $user instanceof User) {
            return ['available' => false, 'loop' => []];
        }

        $loop = app(GreplioCustomerSuccessLoopService::class)->stateFor($tenant, $user);
        $weekly = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->latest('generated_at')
            ->first();
        $firstMonth = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_FIRST_MONTH)
            ->latest('generated_at')
            ->first();

        $monthlyService = app(GreplioMonthlyValueReviewService::class);
        $canSeePortfolio = app(LocationAccessService::class)->canViewAllLocations($user, $tenant);
        $monthly = $canSeePortfolio ? $monthlyService->currentReview($tenant) : null;

        return [
            'available' => $loop['available'] ?? false,
            'loop' => $loop,
            'weekly' => $weekly,
            'first_month' => $firstMonth,
            'monthly' => $monthly,
            'monthly_url' => $monthly !== null
                ? MonthlyValueReviewResource::getUrl('view', ['record' => $monthly], true, 'dashboard', tenant: $tenant)
                : null,
            'monthly_history_url' => $canSeePortfolio
                ? MonthlyValueReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant)
                : null,
            'tenant' => $tenant,
        ];
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return Filament::getTenant() !== null
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS);
    }
}
