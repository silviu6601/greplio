<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages\ListLocationSeoEventOpportunities;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LocationSeoEventOpportunityResource extends Resource
{
    protected static ?string $model = LocationSeoEventOpportunity::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 21;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')->label(__('Location'))->searchable()->sortable(),
                TextColumn::make('source_type')->label(__('Source Type'))->badge()->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->headline()->toString())->sortable(),
                TextColumn::make('title')->label(__('Title'))->searchable()->sortable(),
                TextColumn::make('event_date')->label(__('Date'))->date()->sortable(),
                TextColumn::make('source_domain')->label(__('Source Domain'))->searchable(),
                TextColumn::make('relevance_score')->label(__('Relevance'))->sortable(),
                TextColumn::make('confidence_score')->label(__('Confidence'))->sortable(),
                TextColumn::make('status')->label(__('Status'))->badge()->sortable(),
            ])
            ->filters([
                SelectFilter::make('location_id')->label(__('Location'))->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('source_type')->label(__('Source Type'))->options(['local_event_search' => 'Local event search', 'seasonal_calendar' => 'Seasonal calendar', 'growth_plan' => 'Growth plan', 'manual' => 'Manual']),
                SelectFilter::make('status')->label(__('Status'))->options(['discovered' => 'Discovered', 'suggested' => 'Suggested', 'dismissed' => 'Dismissed', 'used' => 'Used']),
                Filter::make('date_range')->schema([
                    DatePicker::make('from')->label(__('From')),
                    DatePicker::make('until')->label(__('Until')),
                ])->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('event_date', '>=', $date))
                    ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('event_date', '<=', $date))),
                Filter::make('high_confidence')->label(__('High relevance/confidence'))->query(fn (Builder $query): Builder => $query->where('relevance_score', '>=', 70)->where('confidence_score', '>=', 70)),
            ])
            ->recordActions([
                Action::make('generateSuggestionFromEvent')
                    ->label(__('Generate suggestion from event'))
                    ->icon('heroicon-o-sparkles')
                    ->action(function (LocationSeoEventOpportunity $record, LocationSeoSuggestionService $service): void {
                        if ($record->tenant_id === Filament::getTenant()->id && $record->location !== null) {
                            $record->update(['status' => 'suggested']);
                            $service->generateForLocation($record->location);
                        }
                    }),
                ActionGroup::make([
                    self::statusAction('dismiss', __('Dismiss'), 'dismissed'),
                    self::statusAction('markUsed', __('Mark used'), 'used'),
                    Action::make('openSourceUrl')->label(__('Open source URL'))->icon('heroicon-o-arrow-top-right-on-square')->url(fn (LocationSeoEventOpportunity $record): ?string => $record->source_url)->openUrlInNewTab()->visible(fn (LocationSeoEventOpportunity $record): bool => filled($record->source_url)),
                    Action::make('deleteArchive')->label(__('Delete/archive'))->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()->action(fn (LocationSeoEventOpportunity $record): ?bool => $record->tenant_id === Filament::getTenant()->id ? $record->delete() : null),
                ])->icon('heroicon-o-ellipsis-vertical')->iconButton(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('event_date', 'asc')
            ->emptyStateHeading(__('No Location SEO Opportunities yet'))
            ->emptyStateDescription(__('Local event and seasonal opportunities appear after Greplio has a connected location to watch. Connect your Google Business Profile, then Greplio can suggest timely content ideas for that business area.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function getPages(): array
    {
        return ['index' => ListLocationSeoEventOpportunities::route('/')];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageSeo();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageSeo();
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    private static function canManageSeo(): bool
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
        return __('Location SEO Opportunities');
    }

    private static function statusAction(string $name, string $label, string $status): Action
    {
        return Action::make($name)
            ->label($label)
            ->requiresConfirmation()
            ->action(fn (LocationSeoEventOpportunity $record): ?bool => $record->tenant_id === Filament::getTenant()->id ? $record->update(['status' => $status]) : null);
    }
}
