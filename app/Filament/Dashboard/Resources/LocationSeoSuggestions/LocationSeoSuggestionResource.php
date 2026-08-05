<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\TenantPermissionService;
use BackedEnum;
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

    protected static ?int $navigationSort = 20;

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
                TextColumn::make('priority')
                    ->label(__('Priority'))
                    ->badge()
                    ->color(fn (string $state): string => self::priorityColor($state))
                    ->sortable(),
                TextColumn::make('recommended_action')
                    ->label(__('Recommended action'))
                    ->state(fn (LocationSeoSuggestion $record): string => self::recommendedAction($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $q) use ($search): void {
                        $q->where('title', 'like', "%{$search}%")->orWhere('suggestion_type', 'like', "%{$search}%");
                    })),
                TextColumn::make('why_it_matters')
                    ->label(__('Why it matters'))
                    ->state(fn (LocationSeoSuggestion $record): string => self::whyItMatters($record))
                    ->limit(80),
                TextColumn::make('next_step')
                    ->label(__('Next step'))
                    ->state(fn (LocationSeoSuggestion $record): string => self::nextStep($record))
                    ->limit(80),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->sortable(),
                TextColumn::make('generated_at')
                    ->label(__('Generated'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('suggestion_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->replace('_', ' ')->headline()->toString()))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source_event_title')
                    ->label(__('Source/Event'))
                    ->limit(40)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('suggested_timing')
                    ->label(__('Suggested Timing'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('provider_source')
                    ->label(__('Provider/Source'))
                    ->state(fn (LocationSeoSuggestion $record): string => self::providerLabel($record))
                    ->badge()
                    ->color(fn (LocationSeoSuggestion $record): string => self::providerColor($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('metadata.ai_failure_reason')
                    ->label(__('Fallback reason'))
                    ->limit(50)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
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
                self::detailsAction(),
                self::copyAction('copyPostText', __('Copy Google post'), 'suggested_post_text', 'copied_post_text'),
                self::copyAction('copyShortVersion', __('Copy short version'), 'suggested_post_short_text', 'copied_short_version'),
                self::copyAction('copyArticleText', __('Copy article/blog version'), 'suggested_article_text', 'copied_article_text'),
                self::copyAction('copyPhotoBrief', __('Copy photo brief'), 'suggested_photo_brief', 'copied_photo_brief'),
                self::copyArticleOutlineAction(),
                ActionGroup::make([
                    self::statusAction('markPlanned', __('Mark Planned'), 'planned', 'heroicon-o-calendar-days'),
                    self::statusAction('markCompleted', __('Mark Completed'), 'completed', 'heroicon-o-check-circle'),
                    self::statusAction('dismiss', __('Dismiss'), 'dismissed', 'heroicon-o-x-circle'),
                    self::reopenAction(),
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
                ])->icon('heroicon-o-ellipsis-vertical')->iconButton(),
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
                return $query->orderByRaw("
                    case priority
                        when 'critical' then 1
                        when 'high' then 2
                        when 'medium' then 3
                        when 'low' then 4
                        else 5
                    end
                ")->orderBy('generated_at', 'desc');
            })
            ->emptyStateHeading(__('Nothing urgent right now'))
            ->emptyStateDescription(__('Greplio will surface profile fixes, Google post ideas, review-driven content, photo opportunities, and local/seasonal suggestions when enough data is available. Greplio does not post automatically. You choose what to publish.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'eventOpportunity'])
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
        return __('Growth Assets');
    }

    public static function getNavigationLabel(): string
    {
        return __('Location SEO Suggestions');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Location SEO Suggestions');
    }

    private static function recommendedAction(LocationSeoSuggestion $record): string
    {
        return match ($record->suggestion_type) {
            'profile_optimization' => __('Complete missing profile: :field', ['field' => str($record->title)->lower()->toString()]),
            'google_post' => __('Publish a fresh Google post'),
            'photo' => __('Add recent venue photos'),
            'review_driven_content' => __('Publish review-supported Google post'),
            'seasonal_content' => __('Publish seasonal local content'),
            'local_event_content' => __('Verify local event before posting'),
            'offer' => __('Review planned offer content'),
            'event' => __('Review planned event content'),
            'product_service' => __('Review product/service content'),
            'article' => __('Draft article content'),
            default => str($record->title)->limit(60, '')->toString(),
        };
    }

    private static function whyItMatters(LocationSeoSuggestion $record): string
    {
        if (filled($record->reason)) {
            return str($record->reason)->limit(80, '')->toString();
        }

        return match ($record->suggestion_type) {
            'profile_optimization' => __('Incomplete profiles rank lower in local search.'),
            'google_post' => __('Regular posts improve local visibility.'),
            'photo' => __('Photos increase customer engagement and trust.'),
            'review_driven_content' => __('Customer themes make authentic content.'),
            'seasonal_content' => __('Timely content connects with local customers.'),
            'local_event_content' => __('Local events drive nearby customer interest.'),
            default => str($record->summary)->limit(80, '')->toString(),
        };
    }

    private static function nextStep(LocationSeoSuggestion $record): string
    {
        if (in_array($record->status, ['dismissed', 'completed'], true)) {
            return str($record->status)->headline()->toString();
        }

        return match ($record->suggestion_type) {
            'profile_optimization' => __('Confirm field value and update manually in Google.'),
            'google_post', 'review_driven_content', 'seasonal_content' => __('Copy post, publish manually, mark completed.'),
            'photo' => __('Take or select real photos, upload to Google.'),
            'local_event_content' => __('Verify event details first, then copy and post.'),
            'offer', 'event', 'product_service' => __('Confirm offer/event is approved, then copy and post.'),
            'article' => __('Review outline, draft article, mark planned.'),
            default => __('Review details, publish manually, mark completed.'),
        };
    }

    private static function detailsAction(): Action
    {
        return Action::make('viewDetails')
            ->label(__('View Details'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Local SEO Action Plan'))
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema([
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
                        'whyItMatters' => self::whyItMatters($record),
                        'nextStep' => self::nextStep($record),
                    ])->render()))
                    ->columnSpanFull(),
            ]);
    }

    private static function copyAction(string $name, string $label, string $field, string $eventType): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon('heroicon-o-clipboard-document')
            ->tooltip(__('Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically.'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->{$field}))
            ->modalHeading($label)
            ->schema([
                Placeholder::make($name)
                    ->label('')
                    ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                        'elementId' => $name.'-'.$record->id,
                        'label' => $label,
                        'text' => (string) $record->{$field},
                    ])->render())),
            ])
            ->after(function (LocationSeoSuggestion $record) use ($eventType): void {
                app(LocationSeoSuggestionService::class)->recordCopyEvent($record, $eventType, auth()->user());
                Notification::make()->success()->title(__('Content ready to copy. Paste into Google Business Profile manually.'))->send();
            });
    }

    private static function copyArticleOutlineAction(): Action
    {
        return Action::make('copyArticleOutline')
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
            ->after(function (LocationSeoSuggestion $record): void {
                app(LocationSeoSuggestionService::class)->recordCopyEvent($record, 'copied_article_outline', auth()->user());
                Notification::make()->success()->title(__('Outline ready to copy.'))->send();
            });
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

    private static function providerLabel(LocationSeoSuggestion $record): string
    {
        return match ($record->ai_provider) {
            'openai', 'openai_v1', 'openai_location_seo_v1' => __('OpenAI'),
            'rule_based_fallback' => __('Rule-based fallback'),
            default => __('Rule-based'),
        };
    }

    private static function providerColor(LocationSeoSuggestion $record): string
    {
        return match ($record->ai_provider) {
            'openai', 'openai_v1', 'openai_location_seo_v1' => 'success',
            'rule_based_fallback' => 'warning',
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
            default => 'warning',
        };
    }

    private static function typeOptions(): array
    {
        return collect(['google_post', 'photo', 'article', 'offer', 'event', 'product_service', 'profile_optimization', 'review_driven_content', 'seasonal_content', 'local_event_content'])
            ->mapWithKeys(fn (string $type): array => [$type => str($type)->replace('_', ' ')->headline()->toString()])
            ->all();
    }

    private static function priorityOptions(): array
    {
        return ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'];
    }

    private static function statusOptions(): array
    {
        return ['suggested' => 'Suggested', 'dismissed' => 'Dismissed', 'planned' => 'Planned', 'completed' => 'Completed'];
    }
}
