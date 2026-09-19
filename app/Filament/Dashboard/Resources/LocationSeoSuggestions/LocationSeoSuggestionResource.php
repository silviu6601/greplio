<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use App\Services\Greplio\LocationSeoSuggestions\ProfileFieldNormalizer;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LocationSeoSuggestionResource extends Resource
{
    protected static ?string $model = LocationSeoSuggestion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 30;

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
                    ->label(__('Suggestion'))
                    ->limit(70)
                    ->searchable(),
                TextColumn::make('customer_category')
                    ->label(__('Type'))
                    ->badge()
                    ->state(fn (LocationSeoSuggestion $record): string => app(LocationSeoSuggestionQueueService::class)->customerCategoryLabel($record))
                    ->color(fn (LocationSeoSuggestion $record): string => self::categoryColor($record->suggestion_type)),
                TextColumn::make('why_now')
                    ->label(__('Why now'))
                    ->state(fn (LocationSeoSuggestion $record): string => self::whyNow($record))
                    ->limit(110),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (LocationSeoSuggestion $record): string => self::customerStatus($record))
                    ->color(fn (LocationSeoSuggestion $record): string => self::customerStatusColor($record))
                    ->sortable(),
                TextColumn::make('generated_at')
                    ->label(__('Generated'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('view')
                    ->label(__('View'))
                    ->options([
                        'best' => __('Best suggestions'),
                        'all' => __('All'),
                    ])
                    ->default('best')
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? 'best';

                        if ($value !== 'best') {
                            return;
                        }

                        self::applyBestNextActions($query);
                        $query->whereNotIn('status', ['dismissed', 'completed']);
                    }),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                Filter::make('latest_run_only')
                    ->label(__('Latest run only'))
                    ->toggle()
                    ->default(false)
                    ->query(fn (Builder $query): Builder => self::applyLatestRunOnly($query)),
                Filter::make('best_next_actions')
                    ->label(__('Best next actions'))
                    ->toggle()
                    ->default(false)
                    ->query(fn (Builder $query): Builder => self::applyBestNextActions($query)),
                SelectFilter::make('priority')->label(__('Priority'))->options(self::priorityOptions()),
                SelectFilter::make('status')->label(__('Status'))->options(self::statusOptions()),
                SelectFilter::make('suggestion_type')->label(__('Type'))->options(self::typeOptions()),
                Filter::make('active_only')
                    ->label(__('Active only'))
                    ->toggle()
                    ->default(true)
                    ->query(fn (Builder $query): Builder => $query->whereIn('status', ['suggested', 'planned'])),
                Filter::make('needs_verification')
                    ->label(__('Needs verification'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where(function (Builder $q): void {
                        $q->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'])
                            ->orWhereNotNull('compliance_warnings')
                            ->orWhere('suggested_post_text', 'like', 'If this is planned and approved%');
                    })),
                Filter::make('generated_at')
                    ->schema([
                        DatePicker::make('generated_from')->label(__('Generated from')),
                        DatePicker::make('generated_until')->label(__('Generated until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['generated_from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('generated_at', '>=', $date))
                        ->when($data['generated_until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('generated_at', '<=', $date))),
                SelectFilter::make('provider_source')
                    ->label(__('Generated By'))
                    ->options([
                        'ai' => 'AI generated',
                        'rule_based' => 'Rule based',
                        'fallback' => 'AI fallback',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'ai' => $query->where('ai_provider', 'like', 'openai%'),
                        'fallback' => $query->where('ai_provider', 'rule_based_fallback'),
                        'rule_based' => $query->where('ai_provider', 'rule_based'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ...self::primaryActions(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    self::bulkStatusAction('bulkMarkPlanned', __('Mark Planned'), 'planned'),
                    self::bulkStatusAction('bulkMarkCompleted', __('Mark Completed'), 'completed'),
                    self::bulkStatusAction('bulkDismiss', __('Dismiss'), 'dismissed'),
                    self::bulkReopenAction(),
                    BulkAction::make('regenerateSelected')->label(__('Regenerate selected'))->icon('heroicon-o-arrow-path')->requiresConfirmation()->action(fn (Collection $records) => self::bulkRegenerate($records))->deselectRecordsAfterCompletion(),
                    BulkAction::make('exportCsv')->label(__('Export CSV'))->icon('heroicon-o-arrow-down-tray')->action(fn (Collection $records): StreamedResponse => self::exportCsv($records)),
                    BulkAction::make('deleteArchiveSelected')->label(__('Delete/archive selected'))->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()->modalHeading(__('Delete selected records?'))->action(fn (Collection $records) => $records->filter(fn (LocationSeoSuggestion $record): bool => $record->tenant_id === Filament::getTenant()->id)->each->delete())->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort(function (Builder $query): Builder {
                return $query->orderBy('generated_at', 'desc')
                    ->orderByRaw("case priority when 'critical' then 1 when 'high' then 2 when 'medium' then 3 else 4 end")
                    ->orderByRaw("case when ai_provider like 'openai%' then 0 else 1 end");
            })
            ->emptyStateHeading(__("You're up to date."))
            ->emptyStateDescription(__("Greplio doesn't see any important content ideas right now."))
            ->emptyStateActions([
                Action::make('addIdeaOrSource')
                    ->label(__('Add idea or source'))
                    ->url(LocationContentIdeaResource::getUrl('create')),
                Action::make('createGooglePost')
                    ->label(__('Create Google post'))
                    ->url(GooglePostResource::getUrl('create')),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('suggestion_type', '!=', 'event_post_draft')
            // Step 24H.4 — one row, one owner: once a post has been prepared
            // from this suggestion, Google Posts owns it and it leaves this
            // opportunity queue.
            ->whereNull('metadata->prepared_as_post_id')
            ->customerContent()
            ->where(function (Builder $q): void {
                $q->whereNull('content_quality_flags')->orWhereJsonDoesntContain('content_quality_flags', 'not_suitable_for_bar_pub');
            })->with(['location', 'eventOpportunity'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocationSeoSuggestions::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return Filament::getTenant() !== null
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageSeo();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageSeo();
    }

    private static function canManageSeo(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth');
    }

    public static function getNavigationLabel(): string
    {
        return __('Suggestions');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Suggestions');
    }

    public static function getModelLabel(): string
    {
        return __('Suggestion');
    }

    public static function shouldRegisterNavigation(): bool
    {
        /*
         * Step 29A — Content Ideas ("What to post next") is the primary
         * customer workflow. The legacy Suggestions queue only reappears as a
         * rollback when Content Ideas is switched off in configuration.
         */
        return ! app(ContentOpportunityPoolService::class)->enabled();
    }

    // ── Filters ──────────────────────────────────────────────

    private static function applyLatestRunOnly(Builder $query): Builder
    {
        $maxDate = LocationSeoSuggestion::query()
            ->whereIn('status', ['suggested', 'planned'])
            ->tap(fn (Builder $q): Builder => LocationScopedDashboardResource::scope($q))
            ->max('generated_at');

        if ($maxDate === null) {
            return $query;
        }

        return $query->whereDate('generated_at', '>=', Carbon::parse($maxDate)->startOfDay());
    }

    private static function applyBestNextActions(Builder $query): Builder
    {
        $tenantId = Filament::getTenant()?->id;

        if ($tenantId === null) {
            return $query;
        }

        $ids = app(LocationSeoSuggestionQueueService::class)->contentCuratedIds($tenantId);

        return $query->whereIn('id', $ids !== [] ? $ids : [0]);
    }

    // ── Display helpers ──────────────────────────────────────

    private static function recommendedAction(LocationSeoSuggestion $record): string
    {
        if ($record->suggestion_type === 'local_event_content' && blank($record->source_event_date)) {
            return __('Verify local event source before creating content');
        }

        return match ($record->suggestion_type) {
            'profile_optimization' => self::profileOptimizationActionLabel($record),
            'google_post' => __('Publish a new Google Business Profile post'),
            'photo' => __('Add recent photos to Google Business Profile'),
            'review_driven_content' => __('Publish a review-supported Google post'),
            'seasonal_content' => __('Publish seasonal local content'),
            'local_event_content' => __('Verify local event before posting'),
            'offer' => __('Review planned offer before posting'),
            'event' => __('Review planned event before posting'),
            'product_service' => __('Review product/service before posting'),
            'article' => __('Draft an article for your blog'),
            default => str($record->title)->limit(65, '')->toString(),
        };
    }

    private static function profileOptimizationActionLabel(LocationSeoSuggestion $record): string
    {
        return ProfileFieldNormalizer::buildLabel(
            ProfileFieldNormalizer::extractFields($record)
        );
    }

    private static function fieldLabel(string $field): string
    {
        return ProfileFieldNormalizer::fieldLabel($field);
    }

    private static function whyItMatters(LocationSeoSuggestion $record): string
    {
        if (filled($record->reason)) {
            return str($record->reason)->limit(80, '')->toString();
        }

        return self::whyItMattersFallback($record);
    }

    private static function whyItMattersFull(LocationSeoSuggestion $record): string
    {
        if (filled($record->reason)) {
            return $record->reason;
        }

        return self::whyItMattersFallback($record);
    }

    private static function whyItMattersFallback(LocationSeoSuggestion $record): string
    {
        return match ($record->suggestion_type) {
            'profile_optimization' => __('Incomplete profiles rank lower in local search.'),
            'google_post' => __('Regular posts improve local search visibility.'),
            'photo' => __('Photos increase customer engagement and trust.'),
            'review_driven_content' => __('Customer themes make authentic, trustworthy content.'),
            'seasonal_content' => __('Timely content connects with local customers.'),
            'local_event_content' => __('Local events drive nearby customer interest. Verify details first.'),
            default => str($record->summary)->limit(80, '')->toString(),
        };
    }

    private static function nextStep(LocationSeoSuggestion $record): string
    {
        if (in_array($record->status, ['dismissed', 'completed'], true)) {
            return str($record->status)->headline()->toString();
        }

        if ($record->suggestion_type === 'local_event_content' && blank($record->source_event_date)) {
            return __('Confirm date and source before drafting or publishing.');
        }

        return match ($record->suggestion_type) {
            'profile_optimization' => __('Confirm the field value and update manually in Google.'),
            'google_post', 'review_driven_content', 'seasonal_content' => filled($record->suggested_post_text)
                ? __('Copy the post, publish manually, mark completed.')
                : __('No ready-to-copy post text. Regenerate or review the suggestion.'),
            'photo' => __('Take or select real photos and upload to Google.'),
            'local_event_content' => __('Verify event details first, then copy and post manually.'),
            'offer', 'event', 'product_service' => __('Confirm the offer/event is approved, then copy and post.'),
            'article' => __('Review the outline, draft article, then mark planned.'),
            default => __('Review details, publish manually, mark completed.'),
        };
    }

    private static function categoryColor(string $type): string
    {
        return match ($type) {
            'profile_optimization' => 'info',
            'photo' => 'warning',
            'local_event_content', 'event' => 'success',
            default => 'gray',
        };
    }

    private static function whyNow(LocationSeoSuggestion $record): string
    {
        return app(LocationSeoSuggestionQueueService::class)->whyNow($record);
    }

    private static function customerStatus(LocationSeoSuggestion $record): string
    {
        if (app(LocationSeoSuggestionQueueService::class)->requiresVerification($record)) {
            return __('Verify first');
        }

        return __(str((string) $record->status)->headline()->toString());
    }

    private static function customerStatusColor(LocationSeoSuggestion $record): string
    {
        if (app(LocationSeoSuggestionQueueService::class)->requiresVerification($record)) {
            return 'warning';
        }

        return match ($record->status) {
            'completed' => 'success',
            'planned' => 'info',
            'dismissed' => 'gray',
            default => 'warning',
        };
    }

    // ── Actions ──────────────────────────────────────────────

    /**
     * @return array<int, Action>
     */
    private static function primaryActions(): array
    {
        return [
            Action::make('createGooglePost')
                ->label(fn (LocationSeoSuggestion $record): string => app(LocationSeoSuggestionQueueService::class)->primaryActionLabel($record))
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->visible(fn (LocationSeoSuggestion $record): bool => ! in_array($record->suggestion_type, ['profile_optimization', 'photo'], true))
                ->url(fn (LocationSeoSuggestion $record): string => GooglePostResource::getUrl('create').'?suggestion_id='.$record->id),
            Action::make('reviewSuggestion')
                ->label(__('Review suggestion'))
                ->icon('heroicon-o-eye')
                ->color('info')
                ->visible(fn (LocationSeoSuggestion $record): bool => in_array($record->suggestion_type, ['profile_optimization', 'photo'], true))
                ->modalHeading(__('Suggestion'))
                ->modalWidth('7xl')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->schema(self::detailsSchema()),
            ActionGroup::make(self::moreActions())
                ->label(__('More'))
                ->icon('heroicon-o-ellipsis-vertical')
                ->iconButton(),
        ];
    }

    /**
     * @return array<int, Action>
     */
    private static function moreActions(): array
    {
        return [
            self::detailsAction(),
            Action::make('copyPostText')
                ->label(__('Copy Google post'))
                ->icon('heroicon-o-clipboard-document')
                ->tooltip(__('Suggestions only. Confirm accuracy before publishing.'))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->visible(fn (LocationSeoSuggestion $record): bool => $record->suggestion_type !== 'profile_optimization' && filled($record->suggested_post_text))
                ->modalHeading(__('Copy Google post'))
                ->schema([
                    Placeholder::make('copyPostText')
                        ->label('')
                        ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                            'elementId' => 'copyPostText-'.$record->id,
                            'label' => __('Google post'),
                            'text' => (string) $record->suggested_post_text,
                        ])->render())),
                ])
                ->after(fn (LocationSeoSuggestion $record) => self::afterCopy($record, 'copied_post_text')),
            Action::make('copyShortVersion')
                ->label(__('Copy short version'))
                ->icon('heroicon-o-clipboard-document')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->visible(fn (LocationSeoSuggestion $record): bool => $record->suggestion_type !== 'profile_optimization' && filled($record->suggested_post_short_text))
                ->modalHeading(__('Copy short version'))
                ->schema([
                    Placeholder::make('copyShortVersion')
                        ->label('')
                        ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                            'elementId' => 'copyShortVersion-'.$record->id,
                            'label' => __('Short version'),
                            'text' => (string) $record->suggested_post_short_text,
                        ])->render())),
                ])
                ->after(fn (LocationSeoSuggestion $record) => self::afterCopy($record, 'copied_short_version')),
            Action::make('copyPhotoBrief')
                ->label(__('Copy photo brief'))
                ->icon('heroicon-o-camera')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->suggested_photo_brief))
                ->modalHeading(__('Copy photo brief'))
                ->schema([
                    Placeholder::make('copyPhotoBrief')
                        ->label('')
                        ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                            'elementId' => 'copyPhotoBrief-'.$record->id,
                            'label' => __('Photo brief'),
                            'text' => (string) $record->suggested_photo_brief,
                        ])->render())),
                ])
                ->after(fn (LocationSeoSuggestion $record) => self::afterCopy($record, 'copied_photo_brief')),
            self::statusAction('markPlanned', __('Mark Planned'), 'planned', 'heroicon-o-calendar-days'),
            self::statusAction('markCompleted', __('Mark Completed'), 'completed', 'heroicon-o-check-circle'),
            self::statusAction('dismiss', __('Dismiss'), 'dismissed', 'heroicon-o-x-circle'),
            self::reopenAction(),
            Action::make('copyArticleText')
                ->label(__('Copy article/blog version'))
                ->icon('heroicon-o-document-text')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->suggested_article_text))
                ->modalHeading(__('Copy article/blog version'))
                ->schema([
                    Placeholder::make('copyArticleText')
                        ->label('')
                        ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                            'elementId' => 'copyArticleText-'.$record->id,
                            'label' => __('Article/blog version'),
                            'text' => (string) $record->suggested_article_text,
                        ])->render())),
                ])
                ->after(fn (LocationSeoSuggestion $record) => self::afterCopy($record, 'copied_article_text')),
            Action::make('copyArticleOutline')
                ->label(__('Copy article outline'))
                ->icon('heroicon-o-document-text')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->suggested_article_outline))
                ->modalHeading(__('Suggested Article Outline'))
                ->schema([
                    Placeholder::make('copyArticleOutlineBlock')
                        ->label('')
                        ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                            'elementId' => 'copy-article-outline-'.$record->id,
                            'label' => __('Suggested Article Outline'),
                            'text' => collect($record->suggested_article_outline ?? [])->map(fn (string $line): string => '- '.$line)->implode("\n"),
                        ])->render())),
                ])
                ->after(fn (LocationSeoSuggestion $record) => self::afterCopy($record, 'copied_article_outline')),
            self::regenerateAction(),
            Action::make('openLocation')
                ->label(__('Open Location'))
                ->icon('heroicon-o-map-pin')
                ->url(fn (LocationSeoSuggestion $record): string => LocationResource::getUrl('edit', ['record' => $record->location])),
            Action::make('deleteArchive')
                ->label(__('Delete/archive'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->action(fn (LocationSeoSuggestion $record): ?bool => $record->tenant_id === Filament::getTenant()->id ? $record->delete() : null),
        ];
    }

    private static function afterCopy(LocationSeoSuggestion $record, string $eventType): void
    {
        app(LocationSeoSuggestionService::class)->recordCopyEvent($record, $eventType, auth()->user());
        Notification::make()->success()->title(__('Content ready. Paste into Google Business Profile manually.'))->send();
    }

    private static function detailsAction(): Action
    {
        return Action::make('viewDetails')
            ->label(__('View evidence'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Local SEO Action Plan'))
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(self::detailsSchema());
    }

    /**
     * @return array<int, Placeholder>
     */
    private static function detailsSchema(): array
    {
        return [
            Placeholder::make('details')
                ->label('')
                ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.location-seo-suggestions.details', [
                    'record' => $record->loadMissing(['location', 'eventOpportunity']),
                    'postTextId' => 'loc-seo-post-'.$record->id,
                    'shortTextId' => 'loc-seo-short-'.$record->id,
                    'articleTextId' => 'loc-seo-article-text-'.$record->id,
                    'photoBriefId' => 'loc-seo-photo-'.$record->id,
                    'articleOutlineId' => 'loc-seo-article-'.$record->id,
                    'recommendedAction' => self::recommendedAction($record),
                    'whyItMatters' => self::whyItMattersFull($record),
                    'nextStep' => self::nextStep($record),
                ])->render()))
                ->columnSpanFull(),
        ];
    }

    private static function statusAction(string $name, string $label, string $status, string $icon): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->requiresConfirmation()
            ->action(function (LocationSeoSuggestion $record, LocationSeoSuggestionService $service) use ($status): void {
                $service->updateStatus($record, $status, auth()->user());
                Notification::make()->success()->title(__('Suggestion updated.'))->send();
            });
    }

    private static function reopenAction(): Action
    {
        return Action::make('reopen')
            ->label(__('Reopen'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->requiresConfirmation()
            ->modalHeading(__('Reopen this suggestion?'))
            ->modalDescription(__('This will return the suggestion to the active queue for review.'))
            ->visible(fn (LocationSeoSuggestion $record): bool => in_array($record->status, ['dismissed', 'planned', 'completed'], true))
            ->action(function (LocationSeoSuggestion $record, LocationSeoSuggestionService $service): void {
                $service->updateStatus($record, 'suggested', auth()->user());
                Notification::make()->success()->title(__('Suggestion reopened.'))->send();
            });
    }

    private static function regenerateAction(): Action
    {
        return Action::make('regenerate')
            ->label(__('Regenerate'))
            ->icon('heroicon-o-arrow-path')
            ->requiresConfirmation()
            ->action(function (LocationSeoSuggestion $record, LocationSeoSuggestionService $service): void {
                if ($record->tenant_id === Filament::getTenant()->id && $record->location !== null) {
                    $service->generateForLocation($record->location, ['provider' => self::regenerationProvider($record)]);
                }
            });
    }

    private static function bulkStatusAction(string $name, string $label, string $status): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->requiresConfirmation()
            ->action(function (Collection $records, LocationSeoSuggestionService $service) use ($status): void {
                foreach ($records as $record) {
                    if ($record->tenant_id === Filament::getTenant()->id) {
                        $service->updateStatus($record, $status, auth()->user());
                    }
                }
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function bulkReopenAction(): BulkAction
    {
        return BulkAction::make('bulkReopen')
            ->label(__('Reopen'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->requiresConfirmation()
            ->action(function (Collection $records, LocationSeoSuggestionService $service): void {
                foreach ($records as $record) {
                    if ($record->tenant_id === Filament::getTenant()->id) {
                        $service->updateStatus($record, 'suggested', auth()->user());
                    }
                }
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function bulkRegenerate(Collection $records): void
    {
        $service = app(LocationSeoSuggestionService::class);
        $records->filter(fn (LocationSeoSuggestion $record): bool => $record->tenant_id === Filament::getTenant()->id && $record->location !== null)
            ->each(fn (LocationSeoSuggestion $record) => $service->generateForLocation($record->location, ['provider' => self::regenerationProvider($record)]));
    }

    private static function exportCsv(Collection $records): StreamedResponse
    {
        return response()->streamDownload(function () use ($records): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['location', 'type', 'priority', 'status', 'title', 'generated_at']);

            foreach ($records as $record) {
                if ($record->tenant_id === Filament::getTenant()->id) {
                    fputcsv($handle, [$record->location?->name, $record->suggestion_type, $record->priority, $record->status, $record->title, $record->generated_at?->toDateTimeString()]);
                }
            }

            fclose($handle);
        }, 'location-seo-suggestions.csv');
    }

    // ── Shared helpers ───────────────────────────────────────

    private static function providerLabel(LocationSeoSuggestion $record): string
    {
        return match ($record->ai_provider) {
            'openai', 'openai_v1', 'openai_location_seo_v1' => __('OpenAI'),
            'rule_based_fallback' => __('AI fallback'),
            default => __('Rule-based'),
        };
    }

    private static function providerColor(LocationSeoSuggestion $record): string
    {
        return match ($record->ai_provider) {
            'openai', 'openai_v1', 'openai_location_seo_v1' => 'success',
            'rule_based_fallback' => 'danger',
            default => 'gray',
        };
    }

    private static function regenerationProvider(LocationSeoSuggestion $record): string
    {
        $requested = data_get($record->metadata, 'requested_provider');

        if ($requested === 'openai' || str_starts_with((string) $record->ai_provider, 'openai') || $record->ai_provider === 'rule_based_fallback') {
            return 'openai';
        }

        return 'rule_based';
    }

    private static function priorityColor(string $state): string
    {
        return match ($state) {
            'critical' => 'danger',
            'high' => 'warning',
            'medium' => 'info',
            default => 'gray',
        };
    }

    private static function statusColor(string $state): string
    {
        return match ($state) {
            'completed' => 'success',
            'planned' => 'info',
            'dismissed' => 'gray',
            'needs_verification' => 'warning',
            default => 'warning',
        };
    }

    private static function publishStatusColor(?string $state): string
    {
        return match ($state) {
            BundleGooglePostPublisher::STATUS_PUBLISHED => 'success',
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE => 'info',
            BundleGooglePostPublisher::STATUS_READY => 'success',
            BundleGooglePostPublisher::STATUS_REJECTED,
            BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION => 'danger',
            BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE => 'warning',
            default => 'gray',
        };
    }

    private static function typeOptions(): array
    {
        return collect(LocationSeoSuggestionQueueService::CONTENT_TYPES)
            ->mapWithKeys(fn (string $type): array => [$type => str($type)->replace('_', ' ')->headline()->toString()])
            ->all();
    }

    private static function isPostTypeSuggestion(LocationSeoSuggestion $record): bool
    {
        return in_array($record->suggestion_type, [
            'google_post',
            'review_driven_content',
            'seasonal_content',
            'local_event_content',
            'offer',
            'event',
            'product_service',
        ], true);
    }

    private static function priorityOptions(): array
    {
        return ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'];
    }

    private static function statusOptions(): array
    {
        return [
            'suggested' => 'Suggested',
            'needs_verification' => 'Needs verification',
            'dismissed' => 'Dismissed',
            'planned' => 'Planned',
            'completed' => 'Completed',
        ];
    }
}
