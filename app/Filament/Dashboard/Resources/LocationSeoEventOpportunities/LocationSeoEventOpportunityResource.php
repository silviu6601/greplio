<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages\ListLocationSeoEventOpportunities;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use App\Services\Greplio\LocationSeoEventOpportunityQueueService;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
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
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('title')
                    ->label(__('Opportunity'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (LocationSeoEventOpportunity $record): ?string => $record->event_date?->toDateString() ?? __('No specific date')),

                TextColumn::make('owner_action')
                    ->label(__('What to do'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'use_this' => __('Use this'),
                        'check_first' => __('Check first'),
                        'not_a_good_fit' => __('Not a good fit'),
                        'historical' => __('Historical'),
                        default => (string) str($state ?? '')->replace('_', ' ')->headline(),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'use_this' => 'success',
                        'check_first' => 'warning',
                        'not_a_good_fit' => 'gray',
                        'historical' => 'gray',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('owner_explanation')
                    ->label(__('Why'))
                    ->limit(80)
                    ->toggleable(),

                TextColumn::make('business_fit')
                    ->label(__('Fit'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'strong_fit' => __('Strong'),
                        'possible_fit' => __('Possible'),
                        'needs_human_review' => __('Needs review'),
                        'not_suitable' => __('Not suitable'),
                        default => (string) str($state ?? '')->replace('_', ' ')->headline(),
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'strong_fit' => 'success',
                        'possible_fit' => 'info',
                        'needs_human_review' => 'warning',
                        'not_suitable' => 'danger',
                        default => 'gray',
                    })
                    ->toggleable(),

                TextColumn::make('suggestions_count')
                    ->label(__('Drafts'))
                    ->state(fn (LocationSeoEventOpportunity $record): int => $record->suggestions->count())
                    ->sortable(),

                TextColumn::make('source_type')
                    ->label(__('Source'))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('quality_score')
                    ->label(__('Quality'))
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('actionability')
                    ->label(__('Technical status'))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('curated_queue')
                    ->label(__('Best opportunities'))
                    ->toggle()
                    ->default(true)
                    ->query(function (Builder $query): Builder {
                        $tenantId = Filament::getTenant()?->id;
                        if ($tenantId === null) {
                            return $query;
                        }
                        $ids = app(LocationSeoEventOpportunityQueueService::class)->getDefaultQueueIds($tenantId);
                        if ($ids === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),

                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),

                SelectFilter::make('owner_action')
                    ->label(__('What to do'))
                    ->options([
                        'use_this' => __('Use this'),
                        'check_first' => __('Check first'),
                        'not_a_good_fit' => __('Not a good fit'),
                        'historical' => __('Historical'),
                    ]),

                SelectFilter::make('business_fit')
                    ->label(__('Business fit'))
                    ->options([
                        'strong_fit' => __('Strong fit'),
                        'possible_fit' => __('Possible fit'),
                        'needs_human_review' => __('Needs review'),
                        'not_suitable' => __('Not suitable'),
                    ]),

                Filter::make('has_event_date')
                    ->label(__('Has event date'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('event_date')),

                Filter::make('has_generated_suggestion')
                    ->label(__('Has draft'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('suggestions')),
            ])
            ->recordActions([
                Action::make('viewPlan')
                    ->label(__('View plan'))
                    ->icon('heroicon-o-document-text')
                    ->modalHeading(fn (LocationSeoEventOpportunity $record): string => $record->title)
                    ->modalContent(fn (LocationSeoEventOpportunity $record) => view('filament.dashboard.location-seo-event-opportunities.view-plan', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close')),

                Action::make('generateDraft')
                    ->label(__('Generate draft'))
                    ->icon('heroicon-o-sparkles')
                    ->visible(function (LocationSeoEventOpportunity $record): bool {
                        $qs = app(LocationSeoEventOpportunityQualityService::class);
                        if (! $qs->generateActionAllowed($record)) {
                            return false;
                        }
                        if (! $record->is_duplicate_canonical) {
                            return false;
                        }

                        return in_array($record->owner_action, ['use_this', 'check_first'], true);
                    })
                    ->requiresConfirmation(function (LocationSeoEventOpportunity $record): bool {
                        return $record->owner_action === 'check_first';
                    })
                    ->modalDescription(function (LocationSeoEventOpportunity $record): ?string {
                        if ($record->owner_action === 'check_first') {
                            return __('This needs verification. Open the source first and confirm the event is relevant before generating.');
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
                                ->title(__('Cannot generate draft'))
                                ->body($qualityService->generateActionBlockedReason($record))
                                ->warning()
                                ->send();

                            return;
                        }
                        $result = $service->generateFromEventOpportunity($record);
                        if (($result['generated'] ?? 0) > 0) {
                            Notification::make()
                                ->title(__('Draft generated'))
                                ->body(__('A draft has been created. Review before publishing.'))
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title(__('No draft generated'))
                                ->body(__('Could not generate a draft.'))
                                ->warning()
                                ->send();
                        }
                    }),

                Action::make('verifySource')
                    ->label(__('Open source'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (LocationSeoEventOpportunity $record): ?string => $record->source_url)
                    ->openUrlInNewTab()
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => filled($record->source_url)),

                ActionGroup::make([
                    self::statusAction('dismiss', __('Dismiss'), 'dismissed'),
                    self::statusAction('markUsed', __('Mark used'), 'used'),
                    Action::make('deleteArchive')
                        ->label(__('Delete'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(fn (LocationSeoEventOpportunity $record): ?bool => $record->tenant_id === Filament::getTenant()->id ? $record->delete() : null),
                ])->icon('heroicon-o-ellipsis-vertical')->iconButton(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('business_fit_score', 'desc')
            ->emptyStateHeading(__('No Location SEO Opportunities yet'))
            ->emptyStateDescription(__('Local event and seasonal opportunities appear after Greplio has a connected location.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->with('suggestions')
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
