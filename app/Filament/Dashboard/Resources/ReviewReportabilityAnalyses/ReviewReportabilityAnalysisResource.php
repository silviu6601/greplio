<?php

namespace App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityConfidence;
use App\Constants\ReviewReportabilityEventType;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
use App\Models\ReviewReportabilityAnalysis;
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
                TextColumn::make('recommended_policy_category')
                    ->label(__('Google Report Category'))
                    ->tooltip(fn (ReviewReportabilityAnalysis $record): string => $record->validGoogleReportCategory() === null
                        ? __('No matching Google report category')
                        : $record->googleReportCategoryDescription())
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->validGoogleReportCategory() === null
                        ? __('No matching category')
                        : $record->googleReportCategoryLabel())
                    ->sortable(),
                TextColumn::make('evidence_snippets')
                    ->label(__('Evidence'))
                    ->state(fn (ReviewReportabilityAnalysis $record): string => str($record->firstCustomerEvidenceSnippet())->limit(80)->toString())
                    ->tooltip(fn (ReviewReportabilityAnalysis $record): string => $record->firstCustomerEvidenceSnippet()),
                TextColumn::make('confidence_level')
                    ->label(__('Confidence'))
                    ->badge()
                    ->state(fn (ReviewReportabilityAnalysis $record): string => $record->validGoogleReportCategory() === null
                        ? __('Owner review')
                        : self::optionLabel(ReviewReportabilityConfidence::options(), $record->confidence_level).' / '.$record->confidence_score.'%')
                    ->color(fn (ReviewReportabilityAnalysis $record): string => self::confidenceColor($record->confidence_level))
                    ->sortable(),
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
            ])
            ->recordActions([
                ActionGroup::make([
                    self::detailsAction(),
                    self::analyzeAction('reanalyze'),
                    self::refreshPolicyCacheAction(),
                    self::openOriginalReviewAction(),
                    self::copySuggestedReportNoteAction(),
                    self::copyOwnerInternalNoteAction(),
                    self::copySuggestedPublicResponseAction(),
                    self::viewSuggestedPublicReplyAction(),
                    self::createOwnerTaskAction(),
                    self::markManuallyReportedAction(),
                    self::markNotReportableAction(),
                    self::markRemovedResolvedAction(),
                    self::updateReportStatusAction(),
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByRaw("CASE status WHEN 'likely_reportable' THEN 1 WHEN 'possibly_reportable' THEN 2 WHEN 'needs_human_review' THEN 3 ELSE 4 END"))
            ->defaultSort('confidence_score', 'desc')
            ->emptyStateHeading(__('No reviews need reportability review.'))
            ->emptyStateDescription(__('Negative or disputed reviews are not always removable. Run Analyze Reportability to check current Google report categories.'));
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
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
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
            ->whereNull('manually_reported_at')
            ->whereIn('status', [
                ReviewReportabilityStatus::LIKELY_REPORTABLE,
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            ])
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
                        'record' => $record->loadMissing(['location', 'review.riskAlerts', 'review.replyDrafts']),
                        'reviewSummaryRows' => self::reviewSummaryRows($record),
                        'recommendationRows' => self::recommendationRows($record),
                        'evidenceRows' => self::evidenceRows($record),
                        'manualSteps' => self::manualSteps(),
                        'statusColor' => self::statusColor($record->status),
                        'confidenceColor' => self::confidenceColor($record->confidence_level),
                        'reportNoteId' => self::reportNoteElementId($record),
                        'publicResponseId' => self::publicResponseElementId($record),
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
                        'text' => (string) $record->suggested_report_note,
                    ])->render())),
            ])
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                $service->recordCopyEvent($record, ReviewReportabilityEventType::NOTE_COPIED, auth()->user());
            })
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => filled($record->suggested_report_note)
                && $record->validGoogleReportCategory() !== null
                && in_array($record->status, [
                    ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                    ReviewReportabilityStatus::LIKELY_REPORTABLE,
                ], true));
    }

    private static function copySuggestedPublicResponseAction(): Action
    {
        return Action::make('copySuggestedPublicResponse')
            ->label(__('Copy Public Response'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->modalHeading(__('Suggested Public Response'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema([
                Placeholder::make('copy_public_response')
                    ->label('')
                    ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                        'elementId' => self::publicResponseElementId($record),
                        'label' => __('Suggested Public Response'),
                        'text' => (string) $record->suggested_public_response,
                    ])->render())),
            ])
            ->action(function (ReviewReportabilityAnalysis $record, ReviewReportabilityService $service): void {
                $service->recordCopyEvent($record, ReviewReportabilityEventType::RESPONSE_COPIED, auth()->user());
            });
    }

    private static function viewSuggestedPublicReplyAction(): Action
    {
        return Action::make('viewSuggestedPublicReply')
            ->label(__('View suggested public reply'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->url(fn (ReviewReportabilityAnalysis $record): string => ReviewResource::getUrl('view', ['record' => $record->review_id]))
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->review?->replyDrafts()->exists() ?? false);
    }

    private static function createOwnerTaskAction(): Action
    {
        return Action::make('createOwnerTask')
            ->label(__('Create owner task'))
            ->icon('heroicon-o-clipboard-document-check')
            ->url(fn (): string => ReputationTaskResource::getUrl('create'))
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW);
    }

    private static function copyOwnerInternalNoteAction(): Action
    {
        return Action::make('copyOwnerInternalNote')
            ->label(__('Copy owner/internal note'))
            ->icon('heroicon-o-clipboard-document')
            ->modalHeading(__('Owner/Internal Note'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema([
                Placeholder::make('copy_owner_note')
                    ->label('')
                    ->content(fn (ReviewReportabilityAnalysis $record): HtmlString => new HtmlString(view('filament.dashboard.review-reportability.copy-block', [
                        'elementId' => 'greplio-owner-note-'.$record->id,
                        'label' => __('Owner/Internal Note'),
                        'text' => (string) ($record->metadata['owner_internal_note'] ?? ''),
                    ])->render())),
            ])
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW
                && $record->validGoogleReportCategory() === null
                && filled($record->metadata['owner_internal_note'] ?? null));
    }

    private static function markManuallyReportedAction(string $name = 'markManuallyReported'): Action
    {
        return Action::make($name)
            ->label(__('Mark reported manually'))
            ->icon('heroicon-o-flag')
            ->requiresConfirmation()
            ->visible(fn (ReviewReportabilityAnalysis $record): bool => $record->validGoogleReportCategory() !== null
                && in_array($record->status, [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE], true))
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
        return [
            ['label' => __('Reportability status'), 'value' => self::statusLabel($record->status), 'badge' => self::statusColor($record->status)],
            ['label' => __('Google report category'), 'value' => $record->googleReportCategoryLabel()],
            ['label' => __('Category description'), 'value' => $record->googleReportCategoryDescription()],
            ['label' => __('Confidence level / score'), 'value' => self::optionLabel(ReviewReportabilityConfidence::options(), $record->confidence_level).' / '.$record->confidence_score, 'badge' => self::confidenceColor($record->confidence_level)],
            ['label' => __('Recommended action'), 'value' => (string) ($record->metadata['recommended_action'] ?? '-')],
            ['label' => __('Why this may/may not be reportable'), 'value' => (string) ($record->metadata['why_not'] ?? '-')],
            ['label' => __('Google policy checked'), 'value' => ($record->metadata['policy_source_status'] ?? null) === 'static_fallback'
                ? __('Fallback category pack. Refresh policy cache to verify against latest Google guidance.')
                : __('Current cached policy data.')],
            ['label' => __('Manual status'), 'value' => self::reportStatusLabel($record->report_status)],
            ['label' => __('Related risk alerts'), 'value' => self::relatedRiskAlertsSummary($record)],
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

    private static function relatedRiskAlertsSummary(ReviewReportabilityAnalysis $record): string
    {
        $alerts = $record->review?->riskAlerts ?? collect();

        if ($alerts->isEmpty()) {
            return __('None');
        }

        return $alerts
            ->take(3)
            ->map(fn ($alert): string => str((string) ($alert->summary ?: $alert->category ?: __('Risk alert')))->limit(100)->toString())
            ->join(' | ');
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
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => __('Human review'),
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

    private static function reportNoteElementId(ReviewReportabilityAnalysis $record): string
    {
        return 'greplio-report-note-'.$record->id;
    }

    private static function publicResponseElementId(ReviewReportabilityAnalysis $record): string
    {
        return 'greplio-report-response-'.$record->id;
    }

    private static function manualStepsElementId(ReviewReportabilityAnalysis $record): string
    {
        return 'greplio-report-steps-'.$record->id;
    }

    private static function exportCsv(Collection $records): StreamedResponse
    {
        return response()->streamDownload(function () use ($records): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['location', 'rating', 'status', 'category', 'confidence', 'google_reason', 'report_status', 'analyzed_at']);

            foreach ($records as $record) {
                if ($record->tenant_id !== Filament::getTenant()->id) {
                    continue;
                }

                fputcsv($handle, [
                    $record->location?->name,
                    $record->rating,
                    $record->status,
                    $record->googleReportCategoryLabel(),
                    $record->confidence_level,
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
