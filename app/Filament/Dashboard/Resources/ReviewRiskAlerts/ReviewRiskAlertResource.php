<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Models\ReviewRiskAlert;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ReviewRiskAlertResource extends Resource
{
    protected static ?string $model = ReviewRiskAlert::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->limit(80)
                    ->searchable(),
                TextColumn::make('category')
                    ->label(__('Category'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('matched_keyword')
                    ->label(__('Matched Keyword'))
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewRiskAlertStatus::OPEN => __('Open'),
                        ReviewRiskAlertStatus::RESOLVED => __('Resolved'),
                    ]),
                SelectFilter::make('severity')
                    ->label(__('Severity'))
                    ->options(fn () => ReviewRiskAlert::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->distinct()
                        ->pluck('severity', 'severity')
                        ->toArray()),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRiskAlerts::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'review'])
            ->where('tenant_id', Filament::getTenant()->id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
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
        return __('Review Management');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = ReviewRiskAlert::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationLabel(): string
    {
        return __('Risk Alerts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Risk Alerts');
    }

    public static function getModelLabel(): string
    {
        return __('Risk Alert');
    }
}
