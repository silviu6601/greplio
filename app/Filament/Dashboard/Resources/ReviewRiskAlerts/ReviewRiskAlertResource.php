<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ViewReviewRiskAlert;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas\ReviewRiskAlertInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ReviewRiskAlertResource extends Resource
{
    protected static ?string $model = ReviewRiskAlert::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReviewRiskAlertInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ReviewManagementLocationColumn::make(),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->state(fn (ReviewRiskAlert $record): string => filled($record->review?->review_text)
                        ? (string) $record->review?->review_text
                        : __('Rating only'))
                    ->tooltip(__('Customer review text or alert context.'))
                    ->formatStateUsing(fn (string $state): HtmlString => self::reviewPreview($state))
                    ->wrap()
                    ->lineClamp(2)
                    ->width('24rem')
                    ->searchable(),
                TextColumn::make('category')
                    ->label(__('Category'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::categoryLabel($state))
                    ->sortable(),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->tooltip(__('Severity estimates how urgently this issue may need attention.'))
                    ->badge()
                    ->color(fn (string $state): string => self::severityColor($state))
                    ->formatStateUsing(fn (string $state): string => self::severityLabel($state))
                    ->sortable(),
                TextColumn::make('matched_keyword')
                    ->label(__('Matched Keyword'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->tooltip(__('Shows whether this risk item is open, under review, or resolved.'))
                    ->badge()
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('review.reviewed_at')
                    ->label(__('Reviewed At'))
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
                        ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
                        ->distinct()
                        ->pluck('severity', 'severity')
                        ->toArray()),
            ])
            ->emptyStateHeading(__('No risk alerts yet'))
            ->emptyStateDescription(__('Risk alerts appear after reviews are synced and analyzed for urgent language, low ratings, or sensitive issues. Add a location and sync reviews first; Greplio will then show alerts that need attention.'))
            ->recordActions([
                ActionGroup::make([
                    self::viewAlertDetailsAction(),
                    Action::make('resolve')
                        ->label(__('Mark Resolved'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn (ReviewRiskAlert $record): bool => $record->status !== ReviewRiskAlertStatus::RESOLVED)
                        ->requiresConfirmation()
                        ->action(function (ReviewRiskAlert $record): void {
                            if ($record->tenant_id !== Filament::getTenant()->id) {
                                return;
                            }

                            $record->update([
                                'status' => ReviewRiskAlertStatus::RESOLVED,
                                'resolved_at' => now(),
                            ]);

                            Notification::make()
                                ->title(__('Risk alert resolved.'))
                                ->success()
                                ->send();
                        }),
                    Action::make('reopen')
                        ->label(__('Reopen'))
                        ->icon('heroicon-o-arrow-path')
                        ->visible(fn (ReviewRiskAlert $record): bool => $record->status === ReviewRiskAlertStatus::RESOLVED)
                        ->requiresConfirmation()
                        ->action(function (ReviewRiskAlert $record): void {
                            if ($record->tenant_id !== Filament::getTenant()->id) {
                                return;
                            }

                            $record->update([
                                'status' => ReviewRiskAlertStatus::OPEN,
                                'resolved_at' => null,
                            ]);

                            Notification::make()
                                ->title(__('Risk alert reopened.'))
                                ->success()
                                ->send();
                        }),
                    Action::make('openOriginalReview')
                        ->label(__('Open Original Review'))
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->url(fn (ReviewRiskAlert $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
                        ->openUrlInNewTab()
                        ->extraAttributes(['rel' => 'noopener noreferrer'])
                        ->visible(fn (ReviewRiskAlert $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)),
                    DeleteAction::make()
                        ->visible(fn (ReviewRiskAlert $record): bool => auth()->user()?->can('delete', $record) ?? false),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('resolveSelected')
                        ->label(__('Resolve Selected'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;

                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    continue;
                                }

                                $record->update([
                                    'status' => ReviewRiskAlertStatus::RESOLVED,
                                    'resolved_at' => now(),
                                ]);
                                $updated++;
                            }

                            Notification::make()
                                ->title(__('Resolved :count selected risk alerts.', ['count' => $updated]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('reopenSelected')
                        ->label(__('Reopen Selected'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;

                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    continue;
                                }

                                $record->update([
                                    'status' => ReviewRiskAlertStatus::OPEN,
                                    'resolved_at' => null,
                                ]);
                                $updated++;
                            }

                            Notification::make()
                                ->title(__('Reopened :count selected risk alerts.', ['count' => $updated]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    private static function viewAlertDetailsAction(): Action
    {
        return Action::make('viewAlertDetails')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (ReviewRiskAlert $record): string => __('Risk alert · :location', [
                'location' => self::locationLabel($record),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions([
                Action::make('openOriginalReviewFromAlertDetails')
                    ->label(__('Open Original Review'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (ReviewRiskAlert $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
                    ->openUrlInNewTab()
                    ->extraAttributes(['rel' => 'noopener noreferrer'])
                    ->visible(fn (ReviewRiskAlert $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)),
            ])
            ->schema([
                Section::make(__('Review'))
                    ->schema([
                        Placeholder::make('review_rating')
                            ->label(__('Rating'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->review === null ? '-' : "{$record->review->rating}/{$record->review->rating_max}"),
                        Placeholder::make('review_received')
                            ->label(__('Received'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->review?->reviewed_at?->format(config('app.datetime_format')) ?? '-'),
                        Placeholder::make('review_source')
                            ->label(__('Source'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->review === null ? '-' : self::sourceLabel($record->review->provider_slug)),
                        Placeholder::make('review_text_full')
                            ->label(__('Full review text'))
                            ->content(fn (ReviewRiskAlert $record): HtmlString => self::detailTextBlock(
                                filled($record->review?->review_text) ? (string) $record->review?->review_text : __('Rating only'),
                                blank($record->review?->review_text),
                            ))
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
                Section::make(__('Alert Details'))
                    ->schema([
                        Placeholder::make('alert_category')
                            ->label(__('Category'))
                            ->content(fn (ReviewRiskAlert $record): string => self::categoryLabel($record->category)),
                        Placeholder::make('alert_severity')
                            ->label(__('Severity'))
                            ->content(fn (ReviewRiskAlert $record): string => self::severityLabel($record->severity)),
                        Placeholder::make('alert_status')
                            ->label(__('Status'))
                            ->content(fn (ReviewRiskAlert $record): string => self::statusLabel($record->status)),
                        Placeholder::make('alert_matched_keyword')
                            ->label(__('Matched Keyword'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->matched_keyword ?: '-'),
                        Placeholder::make('alert_summary')
                            ->label(__('Summary'))
                            ->content(fn (ReviewRiskAlert $record): HtmlString => self::detailTextBlock($record->summary ?: '-', blank($record->summary)))
                            ->columnSpanFull(),
                        Placeholder::make('alert_recommended_action')
                            ->label(__('Recommended Action'))
                            ->content(fn (ReviewRiskAlert $record): HtmlString => self::detailTextBlock(
                                filled($record->recommended_action) ? __(str($record->recommended_action)->headline()->toString()) : '-',
                                blank($record->recommended_action),
                            ))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    private static function categoryLabel(string $category): string
    {
        return match ($category) {
            ReviewRiskCategory::LOW_RATING => __('Low rating'),
            ReviewRiskCategory::RISKY_KEYWORD => __('Keyword match'),
            ReviewRiskCategory::UNANSWERED_NEGATIVE => __('Escalation needed'),
            ReviewRiskCategory::INDUSTRY_KEYWORD => __('Compliance concern'),
            ReviewRiskCategory::REVIEW_INTELLIGENCE => __('Brand risk'),
            default => __(str($category)->replace('_', ' ')->headline()->toString()),
        };
    }

    private static function severityLabel(string $severity): string
    {
        return __(str($severity)->headline()->toString());
    }

    private static function severityColor(string $severity): string
    {
        return match ($severity) {
            'low' => 'success',
            ReviewRiskSeverity::MEDIUM => 'warning',
            ReviewRiskSeverity::HIGH => 'danger',
            ReviewRiskSeverity::CRITICAL => 'danger',
            default => 'gray',
        };
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            ReviewRiskAlertStatus::OPEN => __('Open'),
            ReviewRiskAlertStatus::RESOLVED => __('Resolved'),
            default => __('In review'),
        };
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            ReviewRiskAlertStatus::OPEN => 'warning',
            ReviewRiskAlertStatus::RESOLVED => 'success',
            default => 'info',
        };
    }

    private static function reviewPreview(string $text): HtmlString
    {
        return new HtmlString('<div class="line-clamp-2 max-w-[24rem] min-h-[3.5rem] whitespace-normal break-words text-sm leading-5">'.e(Str::limit(Str::squish($text), 160)).'</div>');
    }

    private static function detailTextBlock(string $text, bool $isMuted = false): HtmlString
    {
        $classes = $isMuted
            ? 'rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-500 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10'
            : 'rounded-lg bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-100 dark:ring-white/10';

        return new HtmlString('<div class="'.$classes.'">'.nl2br(e($text)).'</div>');
    }

    private static function locationLabel(ReviewRiskAlert $record): string
    {
        $name = (string) ($record->location?->name ?: __('Unknown location'));
        $locality = ReviewManagementLocationColumn::locality($record->location);

        return filled($locality) ? "{$name} {$locality}" : $name;
    }

    private static function sourceLabel(?string $provider): string
    {
        return match ($provider) {
            'dataforseo', 'google-business-profile' => __('Google'),
            'fake' => __('Demo'),
            null, '' => __('Unknown'),
            default => __(str($provider)->replace(['-', '_'], ' ')->headline()->toString()),
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRiskAlerts::route('/'),
            'view' => ViewReviewRiskAlert::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'review'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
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
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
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
