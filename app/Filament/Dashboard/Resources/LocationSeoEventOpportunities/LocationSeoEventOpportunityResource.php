<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages\ListLocationSeoEventOpportunities;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityQueueService;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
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
                    ->label(__('Opportunity / Source'))
                    ->searchable()
                    ->sortable()
                    ->description(fn (LocationSeoEventOpportunity $record): string => ($record->event_date?->toDateString() ?? __('No specific date')).' · '.($record->source_domain ?? '')),

                TextColumn::make('draft_status')
                    ->label(__('Draft status'))
                    ->badge()
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        $hasDraft = $record->suggestions->isNotEmpty();
                        $draft = $record->suggestions->first();
                        $isSourceCheck = $record->owner_action_v2 === 'source_draft_needs_verification';
                        $isReady = $record->owner_action_v2 === 'ready_to_draft';
                        $isReview = $record->owner_action_v2 === 'review_existing_draft';

                        if ($isSourceCheck && $hasDraft) {
                            return 'needs_source_check';
                        }
                        if ($isReady || $isReview) {
                            return $hasDraft ? 'draft_ready' : 'can_generate';
                        }
                        if ($hasDraft) {
                            return 'draft_ready';
                        }
                        if (in_array($record->owner_action_v2, ['choose_event_first'], true)) {
                            return 'can_generate';
                        }

                        return match ($record->owner_action_v2) {
                            'skip', 'historical' => 'not_suitable',
                            default => 'no_draft',
                        };
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'draft_ready' => __('Draft ready'),
                        'needs_source_check' => __('Needs source check'),
                        'can_generate' => __('Can generate draft'),
                        'not_suitable' => __('Not suitable'),
                        'no_draft' => __('No draft'),
                        default => (string) str($state)->replace('_', ' ')->headline(),
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'draft_ready' => 'success',
                        'needs_source_check' => 'warning',
                        'can_generate' => 'info',
                        'not_suitable' => 'gray',
                        default => 'gray',
                    }),

                TextColumn::make('draft_excerpt')
                    ->label(__('Suggested post'))
                    ->state(function (LocationSeoEventOpportunity $record): ?string {
                        $draft = $record->suggestions->first();
                        if ($draft === null) {
                            return __('No draft yet');
                        }
                        $text = $draft->suggested_post_short_text ?? $draft->suggested_post_text ?? null;
                        if ($text === null) {
                            return __('No draft yet');
                        }

                        return Str::limit((string) $text, 120);
                    })
                    ->limit(120),

                TextColumn::make('verify_note')
                    ->label(__('What to verify'))
                    ->state(function (LocationSeoEventOpportunity $record): string {
                        if ($record->event_record_type === 'event_source_page') {
                            return __('Confirm one event/date from the source before publishing.');
                        }

                        return __('Confirm event details and business fit before publishing.');
                    })
                    ->wrap(),

                TextColumn::make('suggestions_count')
                    ->label(__('Drafts'))
                    ->state(fn (LocationSeoEventOpportunity $record): int => $record->suggestions->count())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('action_queue')
                    ->label(__('Action queue'))
                    ->toggle()
                    ->default(true)
                    ->query(function (Builder $query): Builder {
                        $tenantId = Filament::getTenant()?->id;
                        if ($tenantId === null) {
                            return $query;
                        }
                        $ids = app(LocationSeoEventOpportunityQueueService::class)->getActionQueueIds($tenantId);
                        if ($ids === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),

                Filter::make('event_sources')
                    ->label(__('Event sources'))
                    ->toggle()
                    ->default(false)
                    ->query(fn (Builder $query): Builder => $query
                        ->where('is_duplicate_canonical', true)
                        ->where('owner_action_v2', 'choose_event_first')),

                Filter::make('hidden_view')
                    ->label(__('Hidden'))
                    ->toggle()
                    ->default(false)
                    ->query(fn (Builder $query): Builder => $query
                        ->where('is_duplicate_canonical', true)
                        ->whereIn('owner_action_v2', ['skip', 'historical'])),

                Filter::make('draft_cleanup')
                    ->label(__('Drafts needing source check'))
                    ->toggle()
                    ->default(false)
                    ->query(fn (Builder $query): Builder => $query
                        ->where('is_duplicate_canonical', true)
                        ->where('owner_action_v2', 'source_draft_needs_verification')),

                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),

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

                Action::make('copyDraft')
                    ->label(__('Copy draft'))
                    ->icon('heroicon-o-clipboard')
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => $record->suggestions->isNotEmpty())
                    ->action(function (LocationSeoEventOpportunity $record): void {
                        $draft = $record->suggestions->first();
                        $text = $draft?->suggested_post_text ?? '';
                        if ($text === '') {
                            Notification::make()
                                ->title(__('No draft text to copy'))
                                ->warning()
                                ->send();

                            return;
                        }
                        // Text is displayed in a modal for manual copy
                    })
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

                Action::make('createEventFromSource')
                    ->label(__('Create event from source'))
                    ->icon('heroicon-o-plus-circle')
                    ->visible(fn (LocationSeoEventOpportunity $record): bool => $record->event_record_type === 'event_source_page' && $record->is_duplicate_canonical)
                    ->modalHeading(__('Create specific event from this source'))
                    ->schema([
                        TextInput::make('event_name')->label(__('Event name'))->required()->default(fn (LocationSeoEventOpportunity $record): string => $record->title),
                        DatePicker::make('event_date')->label(__('Event date'))->required()->default(fn (LocationSeoEventOpportunity $record) => $record->event_date),
                        DatePicker::make('event_end_date')->label(__('End date')),
                        TextInput::make('venue')->label(__('Venue / location')),
                        TextInput::make('note')->label(__('Short note')),
                        Checkbox::make('confirmed_exists')->label(__('I confirmed this event exists on the source page'))->required(),
                        Checkbox::make('confirmed_fits')->label(__('This event fits this business'))->required(),
                    ])
                    ->action(function (LocationSeoEventOpportunity $record, array $data): void {
                        if ($record->tenant_id !== Filament::getTenant()->id) {
                            return;
                        }

                        $child = LocationSeoEventOpportunity::create([
                            'tenant_id' => $record->tenant_id,
                            'location_id' => $record->location_id,
                            'source_type' => 'manual_from_source',
                            'title' => $data['event_name'],
                            'event_date' => $data['event_date'],
                            'end_date' => $data['event_end_date'] ?? null,
                            'source_url' => $record->source_url,
                            'source_domain' => $record->source_domain,
                            'opportunity_kind' => 'specific_event',
                            'event_record_type' => 'specific_event',
                            'actionability' => 'ready_to_generate',
                            'owner_action_v2' => 'ready_to_draft',
                            'parent_source_opportunity_id' => $record->id,
                            'relevance_score' => 70,
                            'confidence_score' => 80,
                            'quality_score' => 70,
                            'actionability_score' => 80,
                            'status' => 'discovered',
                            'discovered_at' => now(),
                            'metadata' => [
                                'created_from_source' => true,
                                'source_opportunity_id' => $record->id,
                                'source_opportunity_title' => $record->title,
                                'venue' => $data['venue'] ?? null,
                                'note' => $data['note'] ?? null,
                            ],
                        ]);

                        Notification::make()
                            ->title(__('Specific event created'))
                            ->body(__('You can now generate a draft from this event.'))
                            ->success()
                            ->send();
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
            ->defaultSort('owner_action_v2', 'asc')
            ->emptyStateHeading(__('No ready events found yet'))
            ->emptyStateDescription(__('Open Event sources to pick one specific event, then create a draft.'));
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
