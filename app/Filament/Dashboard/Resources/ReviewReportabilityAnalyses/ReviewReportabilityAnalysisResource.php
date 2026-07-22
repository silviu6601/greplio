<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityConfidence;
use App\Constants\ReviewReportabilityEventType;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\ReviewReportSuccessChance;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\AiReplySettingsResolver;
use App\Services\Greplio\GooglePolicyValidationService;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReportabilityService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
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

class ReviewReportabilityAnalysisResource extends Resource
{
    protected static ?string $model = ReviewReportabilityAnalysis::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ReviewManagementLocationColumn::make(),
                TextColumn::make('rating')
                    ->label(__('Rating'))
                    ->tooltip(__('Google star rating for the review.'))
                    ->sortable()
                    ->formatStateUsing(fn (int $state): string => "{$state}/5"),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => filled($record->review?->review_text)
                        ? (string) $record->review?->review_text
                        : __('No written review'))
                    ->tooltip(fn (ReviewReportabilityAnalysis $record): string => filled($record->review?->review_text)
                        ? (string) $record->review?->review_text
                        : __('No written review'))
                    ->limit(90)
                    ->searchable(),
                TextColumn::make('status')
                    ->label(__('Report Status'))
                    ->tooltip(__('Current Google policy review workflow state.'))
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => self::workflowStatusLabel($record))
                    ->color(fn (ReviewReportabilityAnalysis $record): string => self::workflowStatusColor($record))
                    ->sortable(),
                TextColumn::make('suggested_category')
                    ->label(__('Best matching category'))
                    ->tooltip(__('Best matching category is Greplio\'s closest match from Google\'s report menu. Match strength and score show how likely the review is to be accepted as a policy report.'))
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->bestMatchingGoogleCategoryLabel())
                    ->color(fn (ReviewReportabilityAnalysis $record): string => $record->categoryMatchStrengthColor()),
                TextColumn::make('reportability_verdict')
                    ->label(__('Verdict'))
                    ->tooltip(__('Overall reportability assessment: report candidate, longshot, insufficient evidence, or not reportable.'))
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->reportabilityVerdictLabel())
                    ->color(fn (ReviewReportabilityAnalysis $record): string => $record->reportabilityVerdictColor()),
                TextColumn::make('best_owner_action')
                    ->label(__('Best action'))
                    ->tooltip(__('Recommended action: report review, inspect manually, reply publicly, or do not report.'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->bestOwnerActionLabel()),
                TextColumn::make('match_strength')
                    ->label(__('Match strength'))
                    ->tooltip(__('How closely the review matches this Google report category.'))
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->categoryMatchStrengthLabel())
                    ->color(fn (ReviewReportabilityAnalysis $record): string => $record->categoryMatchStrengthColor()),
                TextColumn::make('evidence_snippets')
                    ->label(__('Evidence'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => str($record->firstCustomerEvidenceSnippet())->limit(80)->toString())
                    ->tooltip(fn (ReviewReportabilityAnalysis $record): string => $record->firstCustomerEvidenceSnippet()),
                TextColumn::make('report_success_chance')
                    ->label(__('Report chance'))
                    ->tooltip(fn (ReviewReportabilityAnalysis $record): string => $record->reportChanceLabel().' — '.__('score :score/100', ['score' => $record->reportChanceScore()]))
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->reportChanceLabel())
                    ->color(fn (ReviewReportabilityAnalysis $record): string => self::reportChanceColor($record->reportSuccessChance())),
                TextColumn::make('report_chance_score')
                    ->label(__('Score'))
                    ->tooltip(__('Estimated report success chance (1–100).'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->reportChanceScore().'/100')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('confidence_score', $direction)),
                TextColumn::make('recommended_google_reason')
                    ->label(__('Category Description'))
                    ->tooltip(__('Description of the Google report category that may apply.'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => filled($record->recommended_google_reason)
                        ? str((string) $record->recommended_google_reason)->limit(90)->toString()
                        : '-')
                    ->limit(48)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('report_status')
                    ->label(__('Manual Status'))
                    ->tooltip(__('Tracks whether your team has reported or resolved this item.'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::reportStatusLabel($state))
                    ->color(fn (?string $state): string => self::reportStatusColor($state))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Analyzed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('original_review_url_present')
                    ->label(__('Original Link'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('review.reviewed_at')
                    ->label(__('Received'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('rating')
                    ->label(__('Rating'))
                    ->multiple()
                    ->options([
                        1 => '1',
                        2 => '2',
                        3 => '3',
                    ]),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(ReviewReportabilityStatus::options()),
                SelectFilter::make('recommended_policy_category')
                    ->label(__('Google Report Category'))
                    ->options(GoogleReviewReportCategory::options()),
                SelectFilter::make('confidence_level')
                    ->label(__('Confidence'))
                    ->options(ReviewReportabilityConfidence::options()),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                TernaryFilter::make('manually_reported_at')
                    ->label(__('Manually Reported'))
                    ->nullable()
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('manually_reported_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('manually_reported_at'),
                    ),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('created_from')
                            ->label(__('Analyzed from')),
                        DatePicker::make('created_until')
                            ->label(__('Analyzed until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['created_from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['created_until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date))),
                TernaryFilter::make('include_above_threshold')
                    ->label(__('Include reviews above threshold'))
                    ->default(false)
                    ->queries(
                        true: fn (Builder $query): Builder => $query,
                        false: fn (Builder $query): Builder => $query->where('rating', '<=', self::resolveThreshold()),
                    ),
            ])
            ->recordActions([
                ActionGroup::make([
                    // All tiers: details and reanalyze
                    self::detailsAction()->label(fn (ReviewReportabilityAnalysis $record): string => self::tieredInspectLabel($record)),
                    self::analyzeAction('reanalyze'),
                    self::refreshPolicyCacheAction(),
                    // High/Medium only
                    self::openOriginalReviewAction(),
                    self::markManuallyReportedAction(),
                    self::copySuggestedReportNoteAction(),
                    // All tiers: reply and status
                    self::viewSuggestedPublicReplyAction(),
                    self::updateReportStatusAction(),
                    self::markNotReportableAction(),
                    self::markRemovedResolvedAction(),
                    self::deleteAnalysisAction(),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordAction('viewReportabilityDetails')
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('analyzeSelected')
                        ->label(__('Analyze selected'))
                        ->icon('heroicon-o-sparkles')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, ReviewReportabilityService $service): void {
                            self::bulkAnalyze($records, $service, false);
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('reanalyzeSelected')
                        ->label(__('Re-analyze selected'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, ReviewReportabilityService $service): void {
                            self::bulkAnalyze($records, $service, true);
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('markManuallyReported')
                        ->label(__('Mark manually reported'))
                        ->icon('heroicon-o-flag')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, ReviewReportabilityService $service): void {
                            foreach ($records as $record) {
                                if ($record->tenant_id === Filament::getTenant()->id
                                    && auth()->user() !== null
                                    && $record->validGoogleReportCategory() !== null
                                    && in_array($record->status, [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE], true)) {
                                    $service->markManuallyReported($record, auth()->user());
                                }
                            }
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('updateReportStatus')
                        ->label(__('Update report status'))
                        ->icon('heroicon-o-pencil-square')
                        ->schema([
                            Select::make('report_status')
                                ->label(__('Report Status'))
                                ->options(ReviewReportStatus::options())
                                ->required(),
                        ])
                        ->action(function (Collection $records, array $data, ReviewReportabilityService $service): void {
                            foreach ($records as $record) {
                                if ($record->tenant_id === Filament::getTenant()->id) {
                                    $service->updateReportStatus($record, $data['report_status'], auth()->user());
                                }
                            }
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('exportCsv')
                        ->label(__('Export CSV'))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->action(fn (Collection $records): StreamedResponse => self::exportCsv($records)),
                    BulkAction::make('deleteAnalyses')
                        ->label(__('Delete analyses'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading(__('Delete selected records?'))
                        ->action(function (Collection $records): void {
                            $records
                                ->filter(fn (ReviewReportabilityAnalysis $record): bool => $record->tenant_id === Filament::getTenant()->id)
                                ->each
                                ->delete();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByRaw("CASE status WHEN 'likely_reportable' THEN 1 WHEN 'possibly_reportable' THEN 2 ELSE 3 END"))
            ->defaultSort('confidence_score', 'desc')
            ->emptyStateHeading(__('No strong report candidates found.'))
            ->emptyStateDescription(__('We still analyzed your reviews below. Low and very-low chance reviews are shown so you can decide whether to inspect them or focus on a public response.'));
    }

    private static function bulkAnalyze(Collection $records, ReviewReportabilityService $service, bool $force): void
    {
        $analyzed = 0;
        $skipped = 0;

        foreach ($records as $record) {
            if ($record->tenant_id !== Filament::getTenant()->id || $record->review === null) {
                $skipped++;

                continue;
            }

            $service->analyzeReview($record->review, $force);
            $analyzed++;
        }

        Notification::make()
            ->success()
            ->title(__('Analyzed: :analyzed. Skipped: :skipped.', ['analyzed' => $analyzed, 'skipped' => $skipped]))
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewReportabilityAnalyses::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['location', 'review', 'manuallyReportedBy'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->when(! request()->boolean('include_above_threshold', false), function (Builder $query): Builder {
                return $query->where('rating', '<=', self::resolveThreshold());
            });
    }

    public static function resolveThreshold(): int
    {
        if (Filament::getTenant() === null) {
            return 3;
        }

        return app(AiReplySettingsResolver::class)->resolve(Filament::getTenant())->requireApprovalForRatingLte ?? 3;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageReviews();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageReviews();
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

    public static function getNavigationLabel(): string
    {
        return __('Reportable Reviews');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = ReviewReportabilityAnalysis::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->where('rating', '<=', self::resolveThreshold())
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('status', [
                        ReviewReportabilityStatus::LIKELY_REPORTABLE,
                        ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                    ])
                    ->orWhere('status', ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW);
            })
            ->whereNull('manually_reported_at')
            ->whereNotIn('report_status', [
                ReviewReportStatus::REPORTED_MANUALLY,
                ReviewReportStatus::REMOVED,
                ReviewReportStatus::NO_ACTION,
            ])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reportable Reviews');
    }

    public static function getModelLabel(): string
    {
        return __('Review Reportability Analysis');
    }

    private static function canManageReviews(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    private static function tieredInspectLabel(ReviewReportabilityAnalysis $record): string
    {
        return match ($record->reportSuccessChance()) {
            ReviewReportSuccessChance::HIGH => __('Report now'),
            ReviewReportSuccessChance::MEDIUM => __('Inspect before reporting'),
            ReviewReportSuccessChance::LOW => __('Inspect'),
            default => __('View'),
        };
    }

    private static function analyzeAction(string $name): Action
    {
        return Action::make($name)
            ->label(__('Re-check with current Google categories'))
            ->icon('heroicon-o-sparkles')
            ->requiresConfirmation()
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                if ($record->tenant_id !== Filament::getTenant()->id || $record->review === null) {
                    return;
                }

                $service->analyzeReview($record->review, true);

                Notification::make()
                    ->success()
                    ->title(__('Reportability analysis updated.'))
                    ->send();
            });
    }

    private static function refreshPolicyCacheAction(string $name = 'refreshPolicyCache'): Action
    {
        return Action::make($name)
            ->label(__('Refresh Google policy cache'))
            ->icon('heroicon-o-arrow-path')
            ->requiresConfirmation()
            ->action(function (ReviewReportabilityAnalysis $record, GooglePolicyValidationService $policyValidationService, ReviewReportabilityService $service): void {
                $policyValidationService->refresh(false, true);

                if ($record->tenant_id === Filament::getTenant()->id && $record->review !== null) {
                    $service->analyzeReview($record->review, true);
                }

                Notification::make()
                    ->success()
                    ->title(__('Google policy cache refreshed.'))
                    ->send();
            });
    }

    private static function detailsAction(): Action
    {
        return Action::make('viewReportabilityDetails')
            ->label(__('View analysis'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Review policy analysis'))
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions([
                self::openOriginalReviewAction('openOriginalReviewFromDetails'),
                self::markManuallyReportedAction('markManuallyReportedFromDetails'),
                self::markNotReportableAction('markNotReportableFromDetails'),
                self::updateReportStatusAction('updateReportStatusFromDetails'),
                self::analyzeAction('reanalyzeFromDetails'),
            ])
            ->schema([
                Placeholder::make('details')
                    ->label('')
                    ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.details', [
                        'record' => $record->loadMissing(['location', 'review.replyDrafts']),
                        'reviewSummaryRows' => self::reviewSummaryRows($record),
                        'recommendationRows' => self::recommendationRows($record),
                        'evidenceRows' => self::evidenceRows($record),
                        'manualSteps' => self::manualSteps(),
                        'statusColor' => self::statusColor($record->status),
                        'confidenceColor' => self::confidenceColor($record->confidence_level),
                        'reportNoteId' => self::reportNoteElementId($record),
                        'manualStepsId' => self::manualStepsElementId($record),
                    ])->render()))
                    ->columnSpanFull(),
            ]);
    }

    private static function openOriginalReviewAction(string $name = 'openOriginalReview'): Action
    {
        return Action::make($name)
            ->label(__('Open Original Review'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->url(fn (ReviewReportabilityAnalysis $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
            ->openUrlInNewTab()
            ->extraAttributes(['rel' => 'noopener noreferrer'])
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review));
    }

    private static function copySuggestedReportNoteAction(): Action
    {
        return Action::make('copySuggestedReportNote')
            ->label(__('Copy Report Note'))
            ->icon('heroicon-o-clipboard-document')
            ->modalHeading(__('Suggested Report Note'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema([
                Placeholder::make('copy_report_note')
                    ->label('')
                    ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                        'elementId' => self::reportNoteElementId($record),
                        'label' => __('Suggested Manual Report Note'),
                        'text' => (string) ($record->augmentedReportNote() ?? $record->suggested_report_note),
                    ])->render())),
            ])
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                $service->recordCopyEvent($record, ReviewReportabilityEventType::NOTE_COPIED, auth()->user());
            })
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->canCopyReportNote());
    }

    private static function viewSuggestedPublicReplyAction(): Action
    {
        return Action::make('viewSuggestedPublicReply')
            ->label(__('View suggested public reply'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->url(fn (ReviewReportabilityAnalysis $record): string => ReviewResource::getUrl('view', ['record' => $record->review_id]))
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->review?->replyDrafts()->exists() ?? false);
    }

    private static function markManuallyReportedAction(string $name = 'markManuallyReported'): Action
    {
        return Action::make($name)
            ->label(__('Mark reported manually'))
            ->icon('heroicon-o-flag')
            ->requiresConfirmation()
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => in_array($record->reportSuccessChance(), [ReviewReportSuccessChance::HIGH, ReviewReportSuccessChance::MEDIUM], true))
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                if (auth()->user() === null) {
                    return;
                }

                $service->markManuallyReported($record, auth()->user());
                Notification::make()->success()->title(__('Review marked as manually reported.'))->send();
            });
    }

    private static function updateReportStatusAction(string $name = 'updateReportStatus'): Action
    {
        return Action::make($name)
            ->label(__('Update Status'))
            ->icon('heroicon-o-pencil-square')
            ->schema([
                Select::make('report_status')
                    ->label(__('Report Status'))
                    ->options(ReviewReportStatus::options())
                    ->required(),
            ])
            ->action(function (ReviewReportabilityAnalysis $record, array $data, ReviewReportabilityService $service): void {
                $service->updateReportStatus($record, $data['report_status'], auth()->user());
                Notification::make()->success()->title(__('Report status updated.'))->send();
            });
    }

    private static function markNotReportableAction(string $name = 'markNotReportable'): Action
    {
        return Action::make($name)
            ->label(__('Mark not reportable'))
            ->icon('heroicon-o-x-circle')
            ->requiresConfirmation()
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                $service->updateReportStatus($record, ReviewReportStatus::NO_ACTION, auth()->user(), [
                    'reason' => 'marked_not_reportable',
                ]);

                Notification::make()->success()->title(__('Review marked not reportable.'))->send();
            });
    }

    private static function markRemovedResolvedAction(string $name = 'markRemovedResolved'): Action
    {
        return Action::make($name)
            ->label(__('Dismiss / resolved'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->report_status !== ReviewReportStatus::REMOVED)
            ->requiresConfirmation()
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                $service->updateReportStatus($record, ReviewReportStatus::REMOVED, auth()->user());
                Notification::make()->success()->title(__('Review marked removed or resolved.'))->send();
            });
    }

    private static function deleteAnalysisAction(): Action
    {
        return Action::make('deleteAnalysis')
            ->label(__('Delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => auth()->user()?->can('delete', $record) ?? false)
            ->action(function (ReviewReportabilityAnalysis $record): void {
                if ($record->tenant_id !== Filament::getTenant()->id) {
                    return;
                }

                $record->delete();

                Notification::make()
                    ->success()
                    ->title(__('Reportability analysis deleted.'))
                    ->send();
            });
    }

    /**
     * @return array<int, array{label: string, value: string, badge?: string}>
     */
    private static function reviewSummaryRows(ReviewReportabilityAnalysis $record): array
    {
        return [
            ['label' => __('Location'), 'value' => (string) ($record->location?->name ?? '-')],
            ['label' => __('Rating'), 'value' => $record->rating.'/5', 'badge' => 'gray'],
            ['label' => __('Experience basis'), 'value' => $record->experienceBasisLabel()],
            ['label' => __('Full review text'), 'value' => filled($record->review?->review_text) ? (string) $record->review?->review_text : __('No written review')],
            ['label' => __('Received'), 'value' => $record->review?->reviewed_at?->format(config('app.datetime_format')) ?? '-'],
            ['label' => __('Original review link'), 'value' => $record->original_review_url_present ? (string) ($record->report_url ?: __('Available')) : __('Unavailable')],
        ];
    }

    private static function locationAddressTooltip(ReviewReportabilityAnalysis $record): string
    {
        $location = $record->location;

        if ($location === null) {
            return __('Address not available yet');
        }

        $address = collect([
            $location->formatted_address,
            $location->address_line_1,
            $location->address_line_2,
            $location->city,
            $location->state,
            $location->postal_code,
            $location->country,
        ])
            ->filter(fn (?string $part): bool => filled($part))
            ->unique()
            ->implode(', ');

        return filled($address) ? $address : __('Address not available yet');
    }

    /**
     * @return array<int, array{label: string, value: string, badge?: string}>
     */
    private static function recommendationRows(ReviewReportabilityAnalysis $record): array
    {
        $evidencePack = $record->evidencePack();
        $whyNot = $record->whyNotReportable();

        return [
            ['label' => __('Reportability status'), 'value' => self::statusLabel($record->status), 'badge' => self::statusColor($record->status)],
            ['label' => __('Verdict'), 'value' => $record->reportabilityVerdictLabel(), 'badge' => $record->reportabilityVerdictColor()],
            ['label' => __('Best action'), 'value' => $record->bestOwnerActionLabel()],
            ['label' => __('Best matching category'), 'value' => $record->bestMatchingGoogleCategoryLabel()],
            ['label' => __('Match strength'), 'value' => $record->categoryMatchStrengthLabel(), 'badge' => $record->categoryMatchStrengthColor()],
            ['label' => __('Report chance'), 'value' => $record->reportChanceLabel(), 'badge' => self::reportChanceColor($record->reportSuccessChance())],
            ['label' => __('Chance score'), 'value' => $record->reportChanceScore().'/100'],
            ['label' => __('Recommendation'), 'value' => $record->reportRecommendation()],
            ['label' => __('Guidance'), 'value' => $record->reportChanceGuardrail()],
            ['label' => __('Why it may match'), 'value' => $evidencePack['why_it_may_match'] ?? '-'],
            ['label' => __('Why Google may reject'), 'value' => $evidencePack['why_google_may_reject'] ?? '-'],
            ['label' => __('Safer action'), 'value' => $whyNot['safer_owner_action'] ?? '-'],
            ['label' => __('Google policy checked'), 'value' => ($record->metadata['policy_source_status'] ?? null) === 'static_fallback'
                 ? __('Fallback category pack. Refresh policy cache to verify against latest Google guidance.')
                 : __('Current cached policy data.')],
            ['label' => __('Manual status'), 'value' => self::reportStatusLabel($record->report_status)],
            ['label' => __('Suggested reply'), 'value' => self::suggestedReplySummary($record)],
        ];
    }

    /**
     * @return array<int, array{category: string, snippet: string, why: string, missing: string}>
     */
    private static function evidenceRows(ReviewReportabilityAnalysis $record): array
    {
        $snippets = array_values($record->customerEvidenceSnippets());
        $missing = array_values($record->missing_evidence ?? []);
        $max = max(count($snippets), count($missing), 1);

        return collect(range(0, $max - 1))
            ->map(fn (int $index): array => [
                'category' => $record->googleReportCategoryLabel(),
                'snippet' => (string) ($snippets[$index] ?? ReviewReportabilityAnalysis::FALLBACK_EVIDENCE),
                'why' => $record->googleReportCategoryDescription(),
                'missing' => (string) ($missing[$index] ?? __('Verify against business records before manual reporting.')),
            ])
            ->values()
            ->all();
    }

    private static function suggestedReplySummary(ReviewReportabilityAnalysis $record): string
    {
        $draft = $record->review?->replyDrafts?->sortByDesc('created_at')->first();

        if ($draft === null || blank($draft->draft_text)) {
            return __('None');
        }

        return str((string) $draft->draft_text)->limit(180)->toString();
    }

    /**
     * @return array<int, string>
     */
    private static function manualSteps(): array
    {
        return [
            __('Open the original review.'),
            __('Click the three-dot menu or flag/report option.'),
            __('Choose the closest Google policy reason.'),
            __('Submit the report.'),
            __('Track status in Google Business Profile / review management tool.'),
            __('Return to Greplio and mark as manually reported.'),
        ];
    }

    /**
     * @param  array<string, string>  $options
     */
    private static function optionLabel(array $options, ?string $state): string
    {
        return $state === null ? '-' : (string) ($options[$state] ?? str($state)->headline());
    }

    private static function statusLabel(?string $state): string
    {
        return match ($state) {
            ReviewReportabilityStatus::NOT_CHECKED => __('Needs review'),
            ReviewReportabilityStatus::LIKELY_REPORTABLE => __('Report now'),
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => __('Inspect before reporting'),
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE => __('Needs review'),
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => __('Inspect'),
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE,
            ReviewReportabilityStatus::NOT_REPORTABLE => __('Not reportable'),
            default => __('Needs review'),
        };
    }

    private static function workflowStatusLabel(ReviewReportabilityAnalysis $record): string
    {
        if (in_array($record->report_status, [ReviewReportStatus::REMOVED, ReviewReportStatus::NO_ACTION], true)) {
            return $record->report_status === ReviewReportStatus::REMOVED ? __('Resolved') : __('Dismissed');
        }

        if ($record->manually_reported_at !== null || $record->report_status === ReviewReportStatus::REPORTED_MANUALLY) {
            return __('Reported manually');
        }

        return self::statusLabel($record->status);
    }

    private static function workflowStatusColor(ReviewReportabilityAnalysis $record): string
    {
        if (in_array($record->report_status, [ReviewReportStatus::REMOVED, ReviewReportStatus::NO_ACTION], true) || $record->manually_reported_at !== null) {
            return 'success';
        }

        return self::statusColor($record->status);
    }

    private static function statusColor(?string $state): string
    {
        return match ($state) {
            ReviewReportabilityStatus::NOT_CHECKED => 'warning',
            ReviewReportabilityStatus::LIKELY_REPORTABLE => 'danger',
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'warning',
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE => 'gray',
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'info',
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE,
            ReviewReportabilityStatus::NOT_REPORTABLE => 'gray',
            default => 'gray',
        };
    }

    private static function reportStatusLabel(?string $state): string
    {
        return match ($state) {
            ReviewReportStatus::REPORTED_MANUALLY => __('Reported manually'),
            ReviewReportStatus::REMOVED => __('Resolved'),
            ReviewReportStatus::REJECTED_BY_GOOGLE => __('Rejected'),
            ReviewReportStatus::APPEALED => __('Needs follow-up'),
            ReviewReportStatus::NO_ACTION => __('Dismissed'),
            default => __('Not reported'),
        };
    }

    private static function reportStatusColor(?string $state): string
    {
        return match ($state) {
            ReviewReportStatus::REPORTED_MANUALLY => 'info',
            ReviewReportStatus::REMOVED,
            ReviewReportStatus::NO_ACTION => 'success',
            ReviewReportStatus::REJECTED_BY_GOOGLE => 'danger',
            ReviewReportStatus::APPEALED => 'warning',
            default => 'gray',
        };
    }

    private static function confidenceColor(?string $state): string
    {
        return match ($state) {
            ReviewReportabilityConfidence::HIGH => 'success',
            ReviewReportabilityConfidence::MEDIUM => 'warning',
            ReviewReportabilityConfidence::LOW => 'gray',
            default => 'gray',
        };
    }

    private static function reportChanceColor(string $state): string
    {
        return match ($state) {
            ReviewReportSuccessChance::HIGH => 'success',
            ReviewReportSuccessChance::MEDIUM => 'warning',
            ReviewReportSuccessChance::LOW => 'info',
            ReviewReportSuccessChance::VERY_LOW => 'gray',
            default => 'gray',
        };
    }

    private static function reportNoteElementId(ReviewReportabilityAnalysis $record): string
    {
        return 'greplio-report-note-'.$record->id;
    }

    private static function manualStepsElementId(ReviewReportabilityAnalysis $record): string
    {
        return 'greplio-report-steps-'.$record->id;
    }

    private static function exportCsv(Collection $records): StreamedResponse
    {
        return response()->streamDownload(function () use ($records): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['location', 'rating', 'status', 'category', 'report_chance_label', 'report_chance_score', 'report_recommendation', 'visible_queue', 'evidence_summary', 'google_reason', 'report_status', 'analyzed_at']);

            foreach ($records as $record) {
                if ($record->tenant_id !== Filament::getTenant()->id) {
                    continue;
                }

                fputcsv($handle, [
                    $record->location?->name,
                    $record->rating,
                    $record->status,
                    $record->googleReportCategoryLabel(),
                    $record->reportChanceLabel(),
                    $record->reportChanceScore(),
                    $record->reportRecommendation(),
                    $record->visibleQueue(),
                    $record->evidenceSummary(),
                    $record->recommended_google_reason,
                    $record->report_status,
                    $record->created_at?->toISOString(),
                ]);
            }

            fclose($handle);
        }, 'greplio-reportable-reviews.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }
}
