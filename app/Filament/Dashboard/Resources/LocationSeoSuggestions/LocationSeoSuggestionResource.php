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
use Filament\Tables\Filters\TernaryFilter;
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
                TextColumn::make('location.name')->label(__('Location'))->searchable()->sortable(),
                TextColumn::make('suggestion_type')->label(__('Type'))->badge()->formatStateUsing(fn (string $state): string => __(str($state)->replace('_', ' ')->headline()->toString()))->sortable(),
                TextColumn::make('priority')->label(__('Priority'))->badge()->color(fn (string $state): string => self::priorityColor($state))->sortable(),
                TextColumn::make('suggested_post_title')->label(__('Post Title'))->state(fn (LocationSeoSuggestion $record): string => $record->suggested_post_title ?: $record->title)->searchable()->sortable(),
                TextColumn::make('summary')->label(__('Summary Preview'))->limit(90),
                TextColumn::make('suggested_timing')->label(__('Suggested Timing'))->toggleable(),
                TextColumn::make('source_event_title')->label(__('Source/Event'))->limit(40)->toggleable(),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (string $state): string => self::statusColor($state))->sortable(),
                TextColumn::make('generated_at')->label(__('Generated At'))->dateTime(config('app.datetime_format'))->sortable(),
                TextColumn::make('provider_source')
                    ->label(__('Provider/Source'))
                    ->state(fn (LocationSeoSuggestion $record): string => self::providerLabel($record))
                    ->badge()
                    ->color(fn (LocationSeoSuggestion $record): string => self::providerColor($record))
                    ->toggleable(),
                TextColumn::make('metadata.ai_failure_reason')
                    ->label(__('Fallback reason'))
                    ->limit(50)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('suggestion_type')->label(__('Suggestion Type'))->options(self::typeOptions()),
                SelectFilter::make('priority')->label(__('Priority'))->options(self::priorityOptions()),
                SelectFilter::make('status')->label(__('Status'))->options(self::statusOptions()),
                Filter::make('generated_at')
                    ->schema([
                        DatePicker::make('generated_from')->label(__('Generated from')),
                        DatePicker::make('generated_until')->label(__('Generated until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['generated_from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('generated_at', '>=', $date))
                        ->when($data['generated_until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('generated_at', '<=', $date))),
                TernaryFilter::make('suggested_post_text')->label(__('Has Post Text'))->nullable()->queries(
                    true: fn (Builder $query): Builder => $query->whereNotNull('suggested_post_text'),
                    false: fn (Builder $query): Builder => $query->whereNull('suggested_post_text'),
                ),
                TernaryFilter::make('suggested_photo_brief')->label(__('Has Photo Brief'))->nullable()->queries(
                    true: fn (Builder $query): Builder => $query->whereNotNull('suggested_photo_brief'),
                    false: fn (Builder $query): Builder => $query->whereNull('suggested_photo_brief'),
                ),
                Filter::make('event_based_only')->label(__('Event-based Only'))->query(fn (Builder $query): Builder => $query->whereIn('suggestion_type', ['event', 'local_event_content'])),
                Filter::make('seasonal_only')->label(__('Seasonal Only'))->query(fn (Builder $query): Builder => $query->where('suggestion_type', 'seasonal_content')),
                TernaryFilter::make('source_event_title')->label(__('Source Event Exists'))->nullable()->queries(
                    true: fn (Builder $query): Builder => $query->whereNotNull('source_event_title'),
                    false: fn (Builder $query): Builder => $query->whereNull('source_event_title'),
                ),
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
                self::copyAction('copyPostText', __('Copy Post Text'), 'suggested_post_text'),
                self::copyAction('copyShortVersion', __('Copy Short Version'), 'suggested_post_short_text'),
                self::copyAction('copyArticleText', __('Copy Article / Blog Version'), 'suggested_article_text'),
                self::copyAction('copyPhotoBrief', __('Copy Photo Brief'), 'suggested_photo_brief'),
                self::copyArticleOutlineAction(),
                ActionGroup::make([
                    self::statusAction('markPlanned', __('Mark Planned'), 'planned', 'heroicon-o-calendar-days'),
                    self::statusAction('markCompleted', __('Mark Completed'), 'completed', 'heroicon-o-check-circle'),
                    self::statusAction('dismiss', __('Dismiss'), 'dismissed', 'heroicon-o-x-circle'),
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
                    BulkAction::make('regenerateSelected')->label(__('Regenerate selected'))->icon('heroicon-o-arrow-path')->requiresConfirmation()->action(fn (Collection $records) => self::bulkRegenerate($records))->deselectRecordsAfterCompletion(),
                    BulkAction::make('exportCsv')->label(__('Export CSV'))->icon('heroicon-o-arrow-down-tray')->action(fn (Collection $records): StreamedResponse => self::exportCsv($records)),
                    BulkAction::make('deleteArchiveSelected')->label(__('Delete/archive selected'))->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()->modalHeading(__('Delete selected records?'))->action(fn (Collection $records) => $records->filter(fn (LocationSeoSuggestion $record): bool => $record->tenant_id === Filament::getTenant()->id)->each->delete())->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('generated_at', 'desc')
            ->emptyStateHeading(__('No Location SEO Suggestions yet'))
            ->emptyStateDescription(__('SEO suggestions appear after a location has profile data and Greplio checks for missing posts, photos, categories, and local content ideas. Add or sync a location first. Suggestions are advisory only. Confirm accuracy before publishing. Greplio does not post to Google automatically.'));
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

    private static function detailsAction(): Action
    {
        return Action::make('viewDetails')
            ->label(__('View Details'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Location SEO Suggestion Details'))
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
                        'manualSteps' => self::manualSteps(),
                    ])->render()))
                    ->columnSpanFull(),
            ]);
    }

    private static function copyAction(string $name, string $label, string $field): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon('heroicon-o-clipboard-document')
            ->tooltip(__('Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically.'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->{$field}))
            ->schema([
                Placeholder::make($name)
                    ->label('')
                    ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                        'elementId' => $name.'-'.$record->id,
                        'label' => $label,
                        'text' => (string) $record->{$field},
                    ])->render())),
            ]);
    }

    private static function copyArticleOutlineAction(): Action
    {
        return Action::make('copyArticleOutline')
            ->label(__('Copy Article Outline'))
            ->icon('heroicon-o-document-text')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->visible(fn (LocationSeoSuggestion $record): bool => filled($record->suggested_article_outline))
            ->schema([
                Placeholder::make('copyArticleOutlineBlock')
                    ->label('')
                    ->content(fn (LocationSeoSuggestion $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                        'elementId' => 'copy-article-outline-'.$record->id,
                        'label' => __('Suggested Article Outline'),
                        'text' => collect($record->suggested_article_outline ?? [])->map(fn (string $line): string => '- '.$line)->implode("\n"),
                    ])->render())),
            ]);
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

    private static function bulkRegenerate(Collection $records): void
    {
        $service = app(LocationSeoSuggestionService::class);
        $records->filter(fn (LocationSeoSuggestion $record): bool => $record->tenant_id === Filament::getTenant()->id && $record->location !== null)
            ->each(fn (LocationSeoSuggestion $record) => $service->generateForLocation($record->location, ['provider' => self::regenerationProvider($record)]));
    }

    /**
     * @return array<int, string>
     */
    private static function manualSteps(): array
    {
        return [
            __('Review the suggestion.'),
            __('Confirm event/offer/service details are accurate.'),
            __('Add a real photo that matches the photo brief.'),
            __('Copy the post text.'),
            __('Publish manually in Google Business Profile.'),
            __('Return to Greplio and mark planned/completed.'),
        ];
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
        return ['suggested' => 'Suggested', 'accepted' => 'Accepted', 'dismissed' => 'Dismissed', 'planned' => 'Planned', 'completed' => 'Completed'];
    }
}
