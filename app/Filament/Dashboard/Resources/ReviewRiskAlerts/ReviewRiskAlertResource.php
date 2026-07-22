<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts;

use App\Constants\ReviewRiskAlertStatus;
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

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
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
                    ->formatStateUsing(fn (mixed $state, ?ReviewRiskAlert $record = null): HtmlString => self::reviewPreview(
                        $record !== null && filled($record->review?->review_text)
                            ? (string) $record->review->review_text
                            : __('Rating only')
                    ))
                    ->tooltip(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? (filled($record->review?->review_text)
                            ? Str::limit((string) $record->review->review_text, 1000)
                            : __('Rating only'))
                        : '-')
                    ->wrap()
                    ->lineClamp(2)
                    ->width('22rem')
                    ->searchable(),
                TextColumn::make('biggest_risk')
                    ->label(__('Biggest risk'))
                    ->formatStateUsing(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? self::biggestRiskLabel($record->getBiggestRiskAttribute())
                        : '-')
                    ->tooltip(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? __('Why: ').$record->getEvidenceAttribute()
                        : '-')
                    ->badge()
                    ->color(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? self::biggestRiskColor($record->getBiggestRiskAttribute())
                        : 'gray'),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->formatStateUsing(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? self::severityLabel($record->getCompositeSeverityAttribute())
                        : '-')
                    ->tooltip(__('Severity estimates how urgently this issue may need attention.'))
                    ->badge()
                    ->color(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? self::severityColor($record->getCompositeSeverityAttribute())
                        : 'gray')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('severity', $direction);
                    }),
                TextColumn::make('recommended_next_step')
                    ->label(__('Recommended next step'))
                    ->formatStateUsing(fn (mixed $state, ?ReviewRiskAlert $record = null): string => $record !== null
                        ? $record->getRecommendedNextStepAttribute()
                        : '-')
                    ->tooltip(__('Suggested action to address this risk.'))
                    ->wrap()
                    ->width('12rem'),
                TextColumn::make('urgency')
                    ->label(__('Urgency'))
                    ->formatStateUsing(fn (?ReviewRiskAlert $record = null): string => $record !== null
                        ? self::urgencyLabel($record->getUrgencyAttribute())
                        : '-')
                    ->tooltip(__('How quickly a manager should act: immediate, same day, within 24h, within 3 days, or monitor.'))
                    ->badge()
                    ->color(fn (?ReviewRiskAlert $record = null): string => self::urgencyColor($record?->getUrgencyAttribute() ?? ''))
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('confidence')
                    ->label(__('Confidence'))
                    ->formatStateUsing(fn (?ReviewRiskAlert $record = null): string => $record !== null
                        ? ucfirst($record->getConfidenceAttribute())
                        : '-')
                    ->tooltip(__('How reliable the risk classification is: high, medium, or low.'))
                    ->badge()
                    ->color(fn (?ReviewRiskAlert $record = null): string => self::confidenceColor($record?->getConfidenceAttribute() ?? ''))
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('incident_cluster_name')
                    ->label(__('Cluster'))
                    ->formatStateUsing(fn (?ReviewRiskAlert $record = null): string => $record?->getIncidentClusterNameAttribute() ?? '-')
                    ->tooltip(__('Incident pattern detected across reviews.'))
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->tooltip(__('Shows whether this risk item is open, under review, or resolved.'))
                    ->badge()
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state))
                    ->sortable(),
                TextColumn::make('review.reviewed_at')
                    ->label(__('Received'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewRiskAlertStatus::OPEN => __('Open'),
                        ReviewRiskAlertStatus::RESOLVED => __('Resolved'),
                        ReviewRiskAlertStatus::DISMISSED => __('Dismissed'),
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
                            ReviewRiskAlert::query()
                                ->where('tenant_id', $record->tenant_id)
                                ->where('review_id', $record->review_id)
                                ->where('status', ReviewRiskAlertStatus::OPEN)
                                ->update([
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
                    Action::make('dismiss')
                        ->label(__('Dismiss'))
                        ->icon('heroicon-o-x-circle')
                        ->color('gray')
                        ->visible(fn (ReviewRiskAlert $record): bool => $record->status !== ReviewRiskAlertStatus::DISMISSED)
                        ->requiresConfirmation()
                        ->action(function (ReviewRiskAlert $record): void {
                            if ($record->tenant_id !== Filament::getTenant()->id) {
                                return;
                            }
                            ReviewRiskAlert::query()
                                ->where('tenant_id', $record->tenant_id)
                                ->where('review_id', $record->review_id)
                                ->where('status', ReviewRiskAlertStatus::OPEN)
                                ->update([
                                    'status' => ReviewRiskAlertStatus::DISMISSED,
                                    'resolved_at' => now(),
                                ]);
                            Notification::make()
                                ->title(__('Risk alert dismissed.'))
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
                                ReviewRiskAlert::query()
                                    ->where('tenant_id', $record->tenant_id)
                                    ->where('review_id', $record->review_id)
                                    ->where('status', ReviewRiskAlertStatus::OPEN)
                                    ->update([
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
                    BulkAction::make('dismissSelected')
                        ->label(__('Dismiss Selected'))
                        ->icon('heroicon-o-x-circle')
                        ->color('gray')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;
                            foreach ($records as $record) {
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    continue;
                                }
                                ReviewRiskAlert::query()
                                    ->where('tenant_id', $record->tenant_id)
                                    ->where('review_id', $record->review_id)
                                    ->where('status', ReviewRiskAlertStatus::OPEN)
                                    ->update([
                                        'status' => ReviewRiskAlertStatus::DISMISSED,
                                        'resolved_at' => now(),
                                    ]);
                                $updated++;
                            }
                            Notification::make()
                                ->title(__('Dismissed :count selected risk alerts.', ['count' => $updated]))
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->defaultSort(function (Builder $query): Builder {
                return $query->orderByRaw(
                    "FIELD(severity, 'critical', 'high', 'medium', 'low')"
                )->orderBy('created_at', 'desc');
            });
    }

    private static function viewAlertDetailsAction(): Action
    {
        return Action::make('viewAlertDetails')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (ReviewRiskAlert $record): string => __('Risk alert :location', ['location' => self::locationLabel($record)]))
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
                                filled($record->review?->review_text) ? (string) $record->review->review_text : __('Rating only'),
                                blank($record->review?->review_text),
                            ))
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
                Section::make(__('Alert Details'))
                    ->schema([
                        Placeholder::make('alert_biggest_risk')
                            ->label(__('Biggest risk'))
                            ->content(fn (ReviewRiskAlert $record): string => self::biggestRiskLabel($record->getBiggestRiskAttribute())),
                        Placeholder::make('alert_severity')
                            ->label(__('Severity'))
                            ->content(fn (ReviewRiskAlert $record): string => self::severityLabel($record->getCompositeSeverityAttribute())),
                        Placeholder::make('alert_next_step')
                            ->label(__('Recommended next step'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->getRecommendedNextStepAttribute()),
                        Placeholder::make('alert_evidence')
                            ->label(__('Why'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->getEvidenceAttribute()),
                        Placeholder::make('alert_status')
                            ->label(__('Status'))
                            ->content(fn (ReviewRiskAlert $record): string => self::statusLabel($record->status)),
                        Placeholder::make('alert_detected')
                            ->label(__('Detected'))
                            ->content(fn (ReviewRiskAlert $record): string => $record->detected_at?->format(config('app.datetime_format')) ?? '-'),
                        Placeholder::make('alert_risk_signals')
                            ->label(__('All risk signals'))
                            ->content(fn (ReviewRiskAlert $record): HtmlString => self::riskSignalsBadges($record->getRiskSignalsAttribute()))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * Render risk signal labels as inline chips for detail views only.
     *
     * @param  array<int, string>  $signals
     */
    private static function riskSignalsBadges(array $signals): HtmlString
    {
        if ($signals === []) {
            return new HtmlString('<span class="text-sm text-gray-400">-</span>');
        }

        $badges = collect($signals)->map(function (string $label): string {
            $color = str_starts_with($label, 'Incident:') ? 'warning' : match ($label) {
                'Brand risk' => 'danger',
                'Low rating' => 'warning',
                'Compliance concern' => 'info',
                'Keyword match' => 'gray',
                'Escalation needed' => 'danger',
                default => 'gray',
            };

            $bg = match ($color) {
                'danger' => 'bg-red-100 text-red-800 ring-red-600/10 dark:bg-red-400/10 dark:text-red-400 dark:ring-red-400/20',
                'warning' => 'bg-amber-100 text-amber-800 ring-amber-600/10 dark:bg-amber-400/10 dark:text-amber-400 dark:ring-amber-400/20',
                'info' => 'bg-blue-100 text-blue-800 ring-blue-600/10 dark:bg-blue-400/10 dark:text-blue-400 dark:ring-blue-400/20',
                default => 'bg-gray-100 text-gray-700 ring-gray-600/10 dark:bg-gray-400/10 dark:text-gray-400 dark:ring-gray-400/20',
            };

            return '<span class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset '.$bg.'">'.e($label).'</span>';
        })->implode(' ');

        return new HtmlString('<div class="flex flex-wrap gap-1">'.$badges.'</div>');
    }

    public static function biggestRiskLabel(string $risk): string
    {
        return match ($risk) {
            'Service recovery risk' => __('Service recovery risk'),
            'Event operations risk' => __('Event operations risk'),
            'Compliance concern' => __('Compliance concern'),
            'Reputation risk' => __('Reputation risk'),
            'Staff/service risk' => __('Staff/service risk'),
            'Keyword match' => __('Keyword match'),
            'Low rating' => __('Low rating'),
            'Low urgency' => __('Low urgency'),
            default => __($risk),
        };
    }

    public static function biggestRiskColor(string $risk): string
    {
        return match ($risk) {
            'Service recovery risk', 'Reputation risk' => 'danger',
            'Event operations risk', 'Compliance concern', 'Staff/service risk' => 'warning',
            'Keyword match' => 'gray',
            'Low rating' => 'info',
            'Low urgency' => 'success',
            default => 'gray',
        };
    }

    public static function severityLabel(string $severity): string
    {
        return match ($severity) {
            ReviewRiskSeverity::LOW => __('Low'),
            ReviewRiskSeverity::MEDIUM => __('Medium'),
            ReviewRiskSeverity::HIGH => __('High'),
            ReviewRiskSeverity::CRITICAL => __('Critical'),
            default => __(str($severity)->headline()->toString()),
        };
    }

    public static function severityColor(string $severity): string
    {
        return match ($severity) {
            ReviewRiskSeverity::LOW => 'success',
            ReviewRiskSeverity::MEDIUM => 'warning',
            ReviewRiskSeverity::HIGH => 'danger',
            ReviewRiskSeverity::CRITICAL => 'danger',
            default => 'gray',
        };
    }

    public static function urgencyLabel(string $urgency): string
    {
        return match ($urgency) {
            'immediate' => __('Immediate'),
            'same_day' => __('Same day'),
            'within_24h' => __('24 hours'),
            'within_3_days' => __('3 days'),
            'monitor' => __('Monitor'),
            default => '-',
        };
    }

    public static function urgencyColor(string $urgency): string
    {
        return match ($urgency) {
            'immediate' => 'danger',
            'same_day' => 'danger',
            'within_24h' => 'warning',
            'within_3_days' => 'info',
            'monitor' => 'success',
            default => 'gray',
        };
    }

    public static function confidenceColor(string $confidence): string
    {
        return match ($confidence) {
            'high' => 'success',
            'medium' => 'warning',
            'low' => 'danger',
            default => 'gray',
        };
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            ReviewRiskAlertStatus::OPEN => __('Open'),
            ReviewRiskAlertStatus::RESOLVED => __('Resolved'),
            ReviewRiskAlertStatus::DISMISSED => __('Dismissed'),
            default => __('In review'),
        };
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            ReviewRiskAlertStatus::OPEN => 'warning',
            ReviewRiskAlertStatus::RESOLVED => 'success',
            ReviewRiskAlertStatus::DISMISSED => 'gray',
            default => 'info',
        };
    }

    private static function reviewPreview(string $text): HtmlString
    {
        return new HtmlString('<div class="line-clamp-2 max-w-[22rem] min-h-[3.5rem] whitespace-normal break-words text-sm leading-5">'.e(Str::limit(Str::squish($text), 160)).'</div>');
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
            ->with(['location', 'review', 'review.riskAlerts'])
            ->whereIn('id', function ($sub) {
                $sub->selectRaw('MAX(id)')
                    ->from('review_risk_alerts')
                    ->where('status', ReviewRiskAlertStatus::OPEN)
                    ->groupBy('review_id');
            })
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
            ->distinct('review_id')
            ->count('review_id');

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
