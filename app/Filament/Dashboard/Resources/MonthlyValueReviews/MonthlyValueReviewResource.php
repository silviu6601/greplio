<?php

namespace App\Filament\Dashboard\Resources\MonthlyValueReviews;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\Pages\ListMonthlyValueReviews;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\Pages\ViewMonthlyValueReview;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\Tables\MonthlyValueReviewsTable;
use App\Models\Tenant;
use App\Models\WeeklyReport;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Step 23A — customer-facing report history + detail for the persisted
 * executive Monthly Greplio Value Review. Pure reads: the review is generated
 * by the scheduled backend job, never on render (0 AI / 0 provider calls).
 */
class MonthlyValueReviewResource extends Resource
{
    protected static ?string $model = WeeklyReport::class;

    protected static ?string $slug = 'monthly-value-reviews';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    /** Step 24H.3 — Monthly Review now lives inside the Reports destination. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 20;

    public static function getNavigationLabel(): string
    {
        return __('Monthly Review');
    }

    public static function getModelLabel(): string
    {
        return __('monthly review');
    }

    public static function getPluralModelLabel(): string
    {
        return __('monthly reviews');
    }

    public static function table(Table $table): Table
    {
        return MonthlyValueReviewsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMonthlyValueReviews::route('/'),
            'view' => ViewMonthlyValueReview::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $tenant = Filament::getTenant();

        $query = parent::getEloquentQuery()
            ->where('period_type', GreplioMonthlyValueReviewService::KIND)
            ->where('status', 'current');

        if (! $tenant instanceof Tenant) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('tenant_id', $tenant->id);

        return $query;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }
}
