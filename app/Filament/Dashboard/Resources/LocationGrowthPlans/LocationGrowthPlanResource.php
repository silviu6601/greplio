<?php

namespace App\Filament\Dashboard\Resources\LocationGrowthPlans;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages\CreateLocationGrowthPlan;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages\EditLocationGrowthPlan;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages\ListLocationGrowthPlans;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationGrowthPlan;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LocationGrowthPlanResource extends Resource
{
    protected static ?string $model = LocationGrowthPlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = 22;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Growth plan guardrails'))
                ->description(__('Tell Greplio what this location is allowed to promote. Greplio uses this as guardrails so it does not invent services, products, offers, or events.'))
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                        ->required(),
                    TagsInput::make('planned_services')
                        ->label(__('Approved services to promote'))
                        ->placeholder(__('Private events, rooftop dining, birthday reservations'))
                        ->helperText(__('Add only real services the business actually offers.'))
                        ->columnSpanFull(),
                    TagsInput::make('planned_products')
                        ->label(__('Approved products / menu items to promote'))
                        ->placeholder(__('Cocktails, brunch menu, craft beer, tasting menu'))
                        ->helperText(__('Add only real products the business actually sells.'))
                        ->columnSpanFull(),
                    TagsInput::make('planned_offers')
                        ->label(__('Approved offers / promotions'))
                        ->placeholder(__('Weekday lunch special, birthday package'))
                        ->helperText(__('Add only real approved promotions. Greplio will not invent discounts.'))
                        ->columnSpanFull(),
                    TagsInput::make('planned_events')
                        ->label(__('Approved events / recurring activities'))
                        ->placeholder(__('Live music Fridays, trivia night, DJ nights'))
                        ->helperText(__('Add only real approved events. Greplio will not invent events.'))
                        ->columnSpanFull(),
                    Textarea::make('notes')->label(__('Notes'))->maxLength(2000)->columnSpanFull(),
                    DatePicker::make('active_from')->label(__('Active from')),
                    DatePicker::make('active_until')->label(__('Active until')),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')->label(__('Location'))->searchable()->sortable(),
                TextColumn::make('planned_services')->label(__('Planned services'))->listWithLineBreaks()->limitList(2),
                TextColumn::make('planned_products')->label(__('Planned products'))->listWithLineBreaks()->limitList(2),
                TextColumn::make('planned_offers')->label(__('Planned offers'))->listWithLineBreaks()->limitList(2),
                TextColumn::make('planned_events')->label(__('Planned events'))->listWithLineBreaks()->limitList(2),
                TextColumn::make('active_from')->label(__('Active from'))->date()->sortable(),
                TextColumn::make('active_until')->label(__('Active until'))->date()->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (LocationGrowthPlan $record): bool => static::canDelete($record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->emptyStateHeading(__('No growth plan yet'))
            ->emptyStateDescription(__('No growth plan yet. Add planned services, products, offers, or events so AI can create more accurate post ideas.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocationGrowthPlans::route('/'),
            'create' => CreateLocationGrowthPlan::route('/create'),
            'edit' => EditLocationGrowthPlan::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageGrowthPlans();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageGrowthPlans();
    }

    private static function canManageGrowthPlans(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }

    public static function getNavigationLabel(): string
    {
        return __('Location Growth Plans');
    }
}
