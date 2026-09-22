<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\WeeklyReports\Pages\ListWeeklyReports;
use App\Filament\Dashboard\Resources\WeeklyReports\Pages\ViewWeeklyReport;
use App\Filament\Dashboard\Resources\WeeklyReports\Schemas\WeeklyReportForm;
use App\Filament\Dashboard\Resources\WeeklyReports\Schemas\WeeklyReportInfolist;
use App\Filament\Dashboard\Resources\WeeklyReports\Tables\WeeklyReportsTable;
use App\Models\WeeklyReport;
use App\Services\Greplio\HqReportLocationScopeService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WeeklyReportResource extends Resource
{
    protected static ?string $model = WeeklyReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    /** Step 24H.3 — HQ Reports now lives inside the Reports destination. */
    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = 11;

    public static function form(Schema $schema): Schema
    {
        return WeeklyReportForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WeeklyReportInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WeeklyReportsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWeeklyReports::route('/'),
            'view' => ViewWeeklyReport::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->where('tenant_id', Filament::getTenant()->id);

        if (auth()->user() === null) {
            return $query->whereRaw('1 = 0');
        }

        return app(HqReportLocationScopeService::class)->scopeQueryForViewer(
            $query,
            auth()->user(),
            Filament::getTenant(),
        );
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canUpdate(Model $record): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Reports');
    }

    public static function getNavigationLabel(): string
    {
        return __('Report History');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Report History');
    }

    public static function getModelLabel(): string
    {
        return __('Report');
    }
}
