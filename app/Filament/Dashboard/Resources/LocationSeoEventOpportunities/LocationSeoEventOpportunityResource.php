<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages\ListLocationSeoEventOpportunities;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventDraftQueueService;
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
use Illuminate\Support\Str;

class LocationSeoEventOpportunityResource extends Resource
{
    protected static ?string $model = LocationSeoEventOpportunity::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 22;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationLabel = 'Event Source Research';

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

                TextColumn::make('draft_idea')
                    ->label(__('Draft idea'))
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        $parts = [$record->title];
                        if ($record->source_domain) {
                            $parts[] = $record->source_domain;
                        }

                        return implode(' · ', $parts);
                    })
                    ->description(function (LocationSeoEventOpportunity $record): ?string {
                        if ($record->event_record_type === 'event_source_page') {
                            return __('Source page — verify details');
                        }

                        return $record->event_date?->toDateString();
                    })
                    ->searchable()
                    ->sortable(),

                TextColumn::make('draft_excerpt')
                    ->label(__('Suggested post'))
                    ->state(function (LocationSeoEventOpportunity $record): ?string {
                        $draft = $record->suggestions->first();
                        if ($draft === null) {
                            return __('No draft yet — generate one to review.');
                        }
                        $text = $draft->suggested_post_short_text ?? $draft->suggested_post_text ?? null;
                        if ($text === null) {
                            return __('No draft yet — generate one to review.');
                        }

                        return Str::limit((string) $text, 120);
                    })
                    ->limit(120),

                TextColumn::make('what_to_verify')
                    ->label(__('What to verify'))
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        if ($record->event_record_type === 'event_source_page') {
                            return __('Confirm one event/date from the source before publishing.');
                        }

                        return __('Confirm event details and business fit before publishing.');
                    })
                    ->wrap(),

                TextColumn::make('queue_bucket_badge')
                    ->label(__('Status'))
                    ->badge()
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        $hasDraft = $record->suggestions->isNotEmpty();
                        $isSourceCheck = $record->owner_action_v2 === 'source_draft_needs_verification';
                        $isHidden = in_array($record->owner_action_v2, ['skip', 'historical'], true);
                        $isReady = in_array($record->owner_action_v2, ['ready_to_draft', 'review_existing_draft'], true);

                        if ($isHidden) {
                            return 'hidden';
                        }
                        if ($isSourceCheck && $hasDraft) {
                            return 'needs_source_check';
                        }
                        if ($isReady && $hasDraft) {
                            return 'draft_ready';
                        }
                        if ($isReady && ! $hasDraft) {
                            return 'can_generate';
                        }

                        return 'can_generate';
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft_ready' => __('Draft ready'),
                        'needs_source_check' => __('Needs source check'),
                        'can_generate' => __('Can generate'),
                        'hidden' => __('Hidden'),
                        default => (string) str($state)->replace('_', ' ')->headline(),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'draft_ready' => 'success',
                        'needs_source_check' => 'warning',
                        'can_generate' => 'info',
                        'hidden' => 'gray',
                        default => 'gray',
                    }),
            ])
            ->filters([
                Filter::make('draft_ready')
                    ->label(__('Drafts ready'))
                    ->toggle()
                    ->default(false)
                    ->query(function (Builder $query): Builder {
                        $tenantId = Filament::getTenant()?->id;
                        if ($tenantId === null) {
                            return $query->whereRaw('1 = 0');
                        }

                        $ids = app(LocationSeoEventDraftQueueService::class)->idsForDraftReady($tenantId);
                        if ($ids === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),

                Filter::make('needs_source_check')
                    ->label(__('Needs source check'))
                    ->toggle()
                    ->default(false)
                    ->query(function (Builder $query): Builder {
                        $tenantId = Filament::getTenant()?->id;
                        if ($tenantId === null) {
                            return $query->whereRaw('1 = 0');
                        }

                        $ids = app(LocationSeoEventDraftQueueService::class)->idsForNeedsSourceCheck($tenantId);
                        if ($ids === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),

                Filter::make('can_generate')
                    ->label(__('Can generate'))
                    ->toggle()
                    ->default(false)
                    ->query(function (Builder $query): Builder {
                        $tenantId = Filament::getTenant()?->id;
                        if ($tenantId === null) {
                            return $query->whereRaw('1 = 0');
                        }

                        $ids = app(LocationSeoEventDraftQueueService::class)->idsForCanGenerate($tenantId);
                        if ($ids === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),

                Filter::make('hidden')
                    ->label(__('Hidden'))
                    ->toggle()
                    ->default(false)
                    ->query(function (Builder $query): Builder {
                        $tenantId = Filament::getTenant()?->id;
                        if ($tenantId === null) {
                            return $query->whereRaw('1 = 0');
                        }

                        $ids = app(LocationSeoEventDraftQueueService::class)->idsForHidden($tenantId);
                        if ($ids === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),

                Filter::make('all')
                    ->label(__('All'))
                    ->toggle()
                    ->default(false)
                    ->query(function (Builder $query): Builder {
                        return $query->where('is_duplicate_canonical', true);
                    }),

                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
            ])
            ->recordActions([
                Action::make('viewDraft')
                    ->label(__('View draft'))
                    ->icon('heroicon-o-document-text')
                    ->modalHeading(fn (LocationSeoEventOpportunity $record): string => $record->title)
                    ->modalContent(fn (LocationSeoEventOpportunity $record) => view('filament.dashboard.location-seo-event-opportunities.view-plan', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close')),

                Action::make('copyDraft')
                    ->label(__('Copy draft'))
                    ->icon('heroicon-o-clipboard')
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => $record->suggestions->isNotEmpty())
                    ->modalHeading(__('Copy draft text'))
                    ->modalContent(function (LocationSeoEventOpportunity $record) {
                        $draft = $record->suggestions->first();
                        $text = $draft?->suggested_post_text ?? '';

                        return view('filament.dashboard.location-seo-event-opportunities.copy-draft', [
                            'record' => $record,
                            'draftText' => $text,
                        ]);
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close')),

                Action::make('regenerateDraft')
                    ->label(__('Regenerate draft'))
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => $record->suggestions->isNotEmpty() && $record->is_duplicate_canonical)
                    ->requiresConfirmation()
                    ->modalDescription(__('This will replace the existing draft. Continue?'))
                    ->action(function (LocationSeoEventOpportunity $record, LocationSeoSuggestionService $service): void {
                        if ($record->tenant_id !== Filament::getTenant()->id || $record->location === null) {
                            return;
                        }
                        $result = $service->generateFromEventOpportunity($record);
                        Notification::make()
                            ->title(($result['generated'] ?? 0) > 0 ? __('Draft regenerated') : __('No draft generated'))
                            ->body(($result['generated'] ?? 0) > 0 ? __('Review before publishing.') : __('Could not regenerate draft.'))
                            ->{($result['generated'] ?? 0) > 0 ? 'success' : 'warning'}()
                            ->send();
                    }),

                Action::make('generateDraft')
                    ->label(__('Generate draft'))
                    ->icon('heroicon-o-sparkles')
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => $record->is_duplicate_canonical && in_array($record->owner_action_v2, ['ready_to_draft', 'review_existing_draft'], true))
                    ->requiresConfirmation(fn (LocationSeoEventOpportunity $record): bool => $record->owner_action_v2 === 'review_existing_draft')
                    ->modalDescription(fn (LocationSeoEventOpportunity $record): ?string => $record->owner_action_v2 === 'review_existing_draft' ? __('This event already has drafts. Review existing drafts before generating a new one.') : null)
                    ->action(function (LocationSeoEventOpportunity $record, LocationSeoSuggestionService $service): void {
                        if ($record->tenant_id !== Filament::getTenant()->id || $record->location === null) {
                            return;
                        }
                        $result = $service->generateFromEventOpportunity($record);
                        Notification::make()
                            ->title(($result['generated'] ?? 0) > 0 ? __('Draft generated') : __('No draft generated'))
                            ->body(($result['generated'] ?? 0) > 0 ? __('Review before publishing.') : __('Could not generate a draft.'))
                            ->{($result['generated'] ?? 0) > 0 ? 'success' : 'warning'}()
                            ->send();
                    }),

                Action::make('openSource')
                    ->label(__('Open source'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (LocationSeoEventOpportunity $record): ?string => $record->source_url)
                    ->openUrlInNewTab()
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => filled($record->source_url)),

                ActionGroup::make([
                    Action::make('markNotRelevant')
                        ->label(__('Mark not relevant'))
                        ->icon('heroicon-o-x-mark')
                        ->requiresConfirmation()
                        ->action(fn (LocationSeoEventOpportunity $record): ?bool => $record->tenant_id === Filament::getTenant()->id ? $record->update(['owner_action_v2' => 'skip']) : null),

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
            ->emptyStateHeading(__('No drafts to review yet'))
            ->emptyStateDescription(__('Greplio will generate drafts automatically when new event opportunities are found. Check back soon.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->with('suggestions')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->tap(function (Builder $query): void {
                $tenantId = Filament::getTenant()?->id;
                if ($tenantId === null) {
                    return;
                }

                // V2 default: show drafts that are ready or need source check.
                // Never show empty table when useful drafts exist.
                $ids = app(LocationSeoEventDraftQueueService::class)->getDefaultQueueIds($tenantId);
                if ($ids !== []) {
                    $query->whereIn('id', $ids);
                }
            });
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
        return __('Location SEO Event Drafts');
    }
}
