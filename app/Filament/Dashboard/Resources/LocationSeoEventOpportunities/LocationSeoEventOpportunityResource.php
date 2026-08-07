<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages\ListLocationSeoEventOpportunities;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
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
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('title')
                    ->label(__('Opportunity'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (LocationSeoEventOpportunity $record): ?string => $record->source_domain),

                TextColumn::make('source_type')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->headline()->toString())
                    ->sortable(),

                TextColumn::make('event_date')
                    ->label(__('Event Date'))
                    ->date()
                    ->placeholder(__('No specific date'))
                    ->sortable(),

                TextColumn::make('actionability')
                    ->label(__('Actionability'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'ready_to_generate' => __('Ready'),
                        'needs_verification' => __('Verify'),
                        'source_page_only' => __('Source Page'),
                        'outdated' => __('Outdated'),
                        'weak' => __('Weak'),
                        default => (string) str($state ?? 'unknown')->replace('_', ' ')->headline(),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'ready_to_generate' => 'success',
                        'needs_verification' => 'warning',
                        'source_page_only' => 'gray',
                        'outdated' => 'danger',
                        'weak' => 'gray',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('quality_score')
                    ->label(__('Quality'))
                    ->numeric()
                    ->sortable()
                    ->color(fn (int $state): string => $state >= 60 ? 'success' : ($state >= 30 ? 'warning' : 'danger')),

                IconColumn::make('verification_required')
                    ->label(__('Verify'))
                    ->boolean()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('suggestions_count')
                    ->label(__('Suggestions'))
                    ->state(fn (LocationSeoEventOpportunity $record): int => $record->suggestions->count())
                    ->sortable(),
            ])
            ->filters([
                Filter::make('action_queue')
                    ->label(__('Action queue (default)'))
                    ->toggle()
                    ->default(true)
                    ->query(fn (Builder $query): Builder => $query
                        ->whereIn('actionability', ['ready_to_generate', 'needs_verification'])),

                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),

                SelectFilter::make('source_type')
                    ->label(__('Source Type'))
                    ->options([
                        'local_event_search' => 'Local event search',
                        'seasonal_calendar' => 'Seasonal calendar',
                    ]),

                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        'discovered' => 'Discovered',
                        'suggested' => 'Suggested',
                        'dismissed' => 'Dismissed',
                        'used' => 'Used',
                    ]),

                SelectFilter::make('actionability')
                    ->label(__('Actionability'))
                    ->options([
                        'ready_to_generate' => __('Ready to generate'),
                        'needs_verification' => __('Needs verification'),
                        'source_page_only' => __('Source page only'),
                        'outdated' => __('Outdated'),
                        'weak' => __('Weak'),
                    ]),

                Filter::make('has_event_date')
                    ->label(__('Has event date'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('event_date')),

                Filter::make('needs_verification')
                    ->label(__('Needs verification'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('verification_required', true)),

                Filter::make('specific_events_only')
                    ->label(__('Specific events only'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('opportunity_kind', 'specific_event')),

                Filter::make('date_range')
                    ->schema([
                        DatePicker::make('from')->label(__('From')),
                        DatePicker::make('until')->label(__('Until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('event_date', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('event_date', '<=', $date))),

                Filter::make('has_generated_suggestion')
                    ->label(__('Has generated suggestion'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('suggestions')),
            ])
            ->recordActions([
                Action::make('generateSuggestionFromEvent')
                    ->label(__('Generate suggestion from event'))
                    ->icon('heroicon-o-sparkles')
                    ->visible(function (LocationSeoEventOpportunity $record): bool {
                        $qs = app(LocationSeoEventOpportunityQualityService::class);
                        if (! $qs->generateActionAllowed($record)) {
                            return false;
                        }

                        return $record->is_duplicate_canonical;
                    })
                    ->requiresConfirmation(function (LocationSeoEventOpportunity $record): bool {
                        return $record->actionability === 'needs_verification';
                    })
                    ->modalDescription(function (LocationSeoEventOpportunity $record): ?string {
                        if ($record->actionability === 'needs_verification') {
                            return __('This opportunity needs human verification. Generate a draft only after confirming the source is relevant.');
                        }

                        return null;
                    })
                    ->modalIcon('heroicon-o-exclamation-triangle')
                    ->action(function (LocationSeoEventOpportunity $record, LocationSeoSuggestionService $service, LocationSeoEventOpportunityQualityService $qualityService): void {
                        if ($record->tenant_id !== Filament::getTenant()->id || $record->location === null) {
                            return;
                        }

                        if (! $qualityService->generateActionAllowed($record)) {
                            Notification::make()
                                ->title(__('Cannot generate suggestion'))
                                ->body($qualityService->generateActionBlockedReason($record))
                                ->warning()
                                ->send();

                            return;
                        }

                        $result = $service->generateFromEventOpportunity($record);

                        if (($result['generated'] ?? 0) > 0) {
                            Notification::make()
                                ->title(__('Suggestion generated'))
                                ->body(__('A suggestion has been created from this event.'))
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title(__('No suggestion generated'))
                                ->body(__('Could not generate a suggestion from this event.'))
                                ->warning()
                                ->send();
                        }
                    }),

                Action::make('verifySource')
                    ->label(__('Open source URL'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (LocationSeoEventOpportunity $record): ?string => $record->source_url)
                    ->openUrlInNewTab()
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => filled($record->source_url)),

                ActionGroup::make([
                    self::statusAction('dismiss', __('Dismiss'), 'dismissed'),
                    self::statusAction('markUsed', __('Mark used'), 'used'),
                    Action::make('deleteArchive')
                        ->label(__('Delete/archive'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(fn (LocationSeoEventOpportunity $record): ?bool => $record->tenant_id === Filament::getTenant()->id ? $record->delete() : null),
                ])->icon('heroicon-o-ellipsis-vertical')->iconButton(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('actionability_score', 'desc')
            ->emptyStateHeading(__('No Location SEO Opportunities yet'))
            ->emptyStateDescription(__('Local event and seasonal opportunities appear after Greplio has a connected location to watch. Connect your Google Business Profile, then Greplio can suggest timely content ideas for that business area.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->with('suggestions')
            ->where('is_duplicate_canonical', true)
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
