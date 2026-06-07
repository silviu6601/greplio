<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyDrafts;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\Greplio\ReviewReplyManualPublishService;
use App\Services\Greplio\ReviewReplyPublishPreparationService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Js;
use Throwable;

class ReviewReplyDraftResource extends Resource
{
    protected static ?string $model = ReviewReplyDraft::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ViewColumn::make('quick_actions')
                    ->label('')
                    ->view('filament.dashboard.review-reply-drafts.quick-actions')
                    ->width('1%')
                    ->alignCenter(),
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->limit(80)
                    ->tooltip(fn (ReviewReplyDraft $record): string => str((string) $record->review?->review_text)->limit(300)->toString())
                    ->searchable(),
                TextColumn::make('review.rating')
                    ->label(__('Rating'))
                    ->state(fn (ReviewReplyDraft $record): string => $record->review === null ? '-' : "{$record->review->rating}/{$record->review->rating_max}")
                    ->sortable(),
                TextColumn::make('draft_text')
                    ->label(__('Draft'))
                    ->limit(100)
                    ->tooltip(fn (ReviewReplyDraft $record): string => str((string) $record->draft_text)->limit(300)->toString())
                    ->searchable(),
                TextColumn::make('source')
                    ->label(__('Source'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : __(str($state)->replace('_', ' ')->headline()->toString()))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('publish_status')
                    ->label(__('Publish Status'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? __('Not Ready') : __(str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('Updated'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('Created'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewReplyDraftStatus::DRAFT => __('Draft'),
                        ReviewReplyDraftStatus::PENDING_REVIEW => __('Pending Review'),
                        ReviewReplyDraftStatus::NEEDS_APPROVAL => __('Needs Approval'),
                        ReviewReplyDraftStatus::APPROVED => __('Approved'),
                        ReviewReplyDraftStatus::REJECTED => __('Rejected'),
                        ReviewReplyDraftStatus::NEEDS_CHANGES => __('Needs Changes'),
                        ReviewReplyDraftStatus::ARCHIVED => __('Archived'),
                    ]),
                SelectFilter::make('requires_approval')
                    ->label(__('Approval Required'))
                    ->options([
                        1 => __('Yes'),
                        0 => __('No'),
                    ]),
                SelectFilter::make('publish_status')
                    ->label(__('Publish Status'))
                    ->options([
                        ReviewReplyPublishStatus::NOT_READY => __('Not Ready'),
                        ReviewReplyPublishStatus::READY_TO_PUBLISH => __('Ready to Publish'),
                        ReviewReplyPublishStatus::PUBLISH_BLOCKED => __('Publish Blocked'),
                        ReviewReplyPublishStatus::PUBLISHED => __('Published'),
                        ReviewReplyPublishStatus::FAILED => __('Failed'),
                    ]),
            ])
            ->recordActions([
                ...self::primaryRowActions(),
                self::secondaryRowActionGroup(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkMarkReadyToPublish')
                        ->label(__('Mark Ready to Publish'))
                        ->icon('heroicon-o-paper-airplane')
                        ->visible(fn (): bool => self::canManageReviewDrafts())
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $service = app(ReviewReplyPublishPreparationService::class);
                            $ready = 0;
                            $blocked = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                try {
                                    $draft = $service->markReadyToPublish($record, auth()->user());

                                    if ($draft->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH) {
                                        $ready++;
                                    } elseif ($draft->publish_status === ReviewReplyPublishStatus::PUBLISH_BLOCKED) {
                                        $blocked++;
                                    } else {
                                        $skipped++;
                                    }
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            self::bulkNotification(__('Ready: :ready. Blocked: :blocked. Skipped: :skipped.', [
                                'ready' => $ready,
                                'blocked' => $blocked,
                                'skipped' => $skipped,
                            ]));
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('bulkMarkManuallyPublished')
                        ->label(__('Mark Manually Published'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn (): bool => self::canManageReviewDrafts())
                        ->requiresConfirmation()
                        ->modalDescription(__('Confirm these replies were already pasted manually in Google. Greplio will only mark them as published locally.'))
                        ->action(function (Collection $records): void {
                            $service = app(ReviewReplyManualPublishService::class);
                            $published = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                try {
                                    $service->markManuallyPublished($record, auth()->user());
                                    $published++;
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            self::bulkNotification(__('Published: :published. Skipped: :skipped.', [
                                'published' => $published,
                                'skipped' => $skipped,
                            ]));
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('bulkNeedsChanges')
                        ->label(__('Mark Needs Changes'))
                        ->icon('heroicon-o-exclamation-triangle')
                        ->visible(fn (): bool => self::canManageReviewDrafts())
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $service = app(ReviewReplyDraftService::class);
                            $updated = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                try {
                                    $service->markNeedsChanges($record, auth()->user(), Filament::getTenant(), 'Bulk marked as needing changes.');
                                    $updated++;
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            self::bulkNotification(__('Needs changes: :updated. Skipped: :skipped.', [
                                'updated' => $updated,
                                'skipped' => $skipped,
                            ]));
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('bulkArchive')
                        ->label(__('Archive Selected Drafts'))
                        ->icon('heroicon-o-archive-box')
                        ->visible(fn (): bool => self::canManageReviewDrafts())
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $service = app(ReviewReplyDraftService::class);
                            $archived = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                try {
                                    $service->archive($record, auth()->user(), Filament::getTenant());
                                    $archived++;
                                } catch (Throwable) {
                                    $skipped++;
                                }
                            }

                            self::bulkNotification(__('Archived: :archived. Skipped: :skipped.', [
                                'archived' => $archived,
                                'skipped' => $skipped,
                            ]));
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    /**
     * @return array<int, Action>
     */
    private static function primaryRowActions(): array
    {
        return [
            self::viewFullDraftAction(),
            self::copyDraftAction('copyDraft'),
            self::openOriginalReviewAction(),
            self::editDraftAction(),
        ];
    }

    private static function secondaryRowActionGroup(): ActionGroup
    {
        return ActionGroup::make(self::secondaryRowActions())
            ->label(__('Reply draft actions'))
            ->icon('heroicon-o-ellipsis-vertical')
            ->iconButton();
    }

    /**
     * @return array<int, Action>
     */
    private static function secondaryRowActions(): array
    {
        return [
            Action::make('markManuallyPublished')
                ->label(__('Mark Manually Published'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (ReviewReplyDraft $record): bool => self::canManageReviewDrafts() && (
                    $record->status === ReviewReplyDraftStatus::APPROVED
                    || $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH
                ))
                ->requiresConfirmation()
                ->modalDescription(__('Confirm you already pasted this reply manually in Google. Greplio will only mark it as published locally.'))
                ->action(function (ReviewReplyDraft $record, ReviewReplyManualPublishService $service): void {
                    $service->markManuallyPublished($record, auth()->user());

                    Notification::make()
                        ->title(__('Reply marked manually published.'))
                        ->success()
                        ->send();
                }),
            Action::make('markReadyToPublish')
                ->label(__('Mark Ready to Publish'))
                ->icon('heroicon-o-paper-airplane')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->publish_status !== ReviewReplyPublishStatus::READY_TO_PUBLISH && self::canManageReviewDrafts())
                ->requiresConfirmation()
                ->modalDescription(__('Publishing to Google is not enabled yet. This only marks the draft ready for publishing.'))
                ->action(fn (ReviewReplyDraft $record, ReviewReplyPublishPreparationService $service) => $service->markReadyToPublish($record, auth()->user())),
            Action::make('unmarkReadyToPublish')
                ->label(__('Unmark Ready'))
                ->icon('heroicon-o-no-symbol')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH && self::canManageReviewDrafts())
                ->requiresConfirmation()
                ->modalDescription(__('Publishing to Google is not enabled yet. This only removes the ready-for-publishing marker.'))
                ->action(fn (ReviewReplyDraft $record, ReviewReplyPublishPreparationService $service) => $service->unmarkReadyToPublish($record, auth()->user())),
            Action::make('blockPublish')
                ->label(__('Block Publish'))
                ->icon('heroicon-o-lock-closed')
                ->visible(fn (): bool => self::canManageReviewDrafts())
                ->schema([
                    Textarea::make('reason')
                        ->label(__('Reason'))
                        ->required()
                        ->maxLength(255),
                ])
                ->action(fn (ReviewReplyDraft $record, ReviewReplyPublishPreparationService $service, array $data) => $service->blockPublish($record, $data['reason'], auth()->user())),
            Action::make('needsChanges')
                ->label(__('Needs Changes'))
                ->icon('heroicon-o-exclamation-triangle')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::NEEDS_CHANGES && self::canManageReviewDrafts())
                ->schema([
                    Textarea::make('rejection_reason')
                        ->label(__('Notes'))
                        ->maxLength(1000),
                ])
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data) => $service->markNeedsChanges($record, auth()->user(), Filament::getTenant(), $data['rejection_reason'] ?? null)),
            Action::make('regenerate')
                ->label(__('Regenerate Draft'))
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => self::canManageReviewDrafts())
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->regenerate($record, auth()->user(), Filament::getTenant())),
            Action::make('approve')
                ->label(__('Approve'))
                ->icon('heroicon-o-hand-thumb-up')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::APPROVED && self::canManageReviewDrafts())
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->approve($record, auth()->user(), Filament::getTenant())),
            Action::make('reject')
                ->label(__('Reject'))
                ->icon('heroicon-o-x-circle')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::REJECTED && self::canManageReviewDrafts())
                ->schema([
                    Textarea::make('rejection_reason')
                        ->label(__('Reason'))
                        ->maxLength(1000),
                ])
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data) => $service->reject($record, auth()->user(), Filament::getTenant(), $data['rejection_reason'] ?? null)),
            Action::make('reset')
                ->label(__('Reset to Draft'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status === ReviewReplyDraftStatus::REJECTED && self::canManageReviewDrafts())
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->resetRejectedToDraft($record, auth()->user(), Filament::getTenant())),
            Action::make('needsApproval')
                ->label(__('Request Approval'))
                ->icon('heroicon-o-shield-check')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::NEEDS_APPROVAL && self::canManageReviewDrafts())
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->markNeedsApproval($record, auth()->user(), Filament::getTenant())),
            Action::make('archive')
                ->label(__('Archive'))
                ->icon('heroicon-o-archive-box')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status !== ReviewReplyDraftStatus::ARCHIVED && self::canManageReviewDrafts())
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->archive($record, auth()->user(), Filament::getTenant())),
            Action::make('viewEventHistory')
                ->label(__('View Event History'))
                ->icon('heroicon-o-clock')
                ->visible(fn (): bool => self::canManageReviewDrafts())
                ->modalSubmitAction(false)
                ->schema([
                    Placeholder::make('events')
                        ->label(__('Events'))
                        ->content(fn (ReviewReplyDraft $record): string => $record->events()
                            ->latest('created_at')
                            ->limit(20)
                            ->get()
                            ->map(fn ($event): string => trim(sprintf(
                                '%s - %s (%s -> %s) %s',
                                $event->created_at?->toDateTimeString() ?? '-',
                                (string) $event->event_type,
                                $event->from_status ?? '-',
                                $event->to_status ?? '-',
                                $event->message ?? '',
                            )))
                            ->implode("\n") ?: __('No events recorded yet.')),
                ]),
        ];
    }

    private static function viewFullDraftAction(): Action
    {
        return Action::make('viewFullDraft')
            ->label(__('View Full Draft'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('Manual Reply'))
            ->modalSubmitAction(false)
            ->extraModalFooterActions(self::manualReplyModalActions())
            ->schema(self::manualReplySchema());
    }

    private static function copyDraftAction(string $name): Action
    {
        return Action::make($name)
            ->label(__('Copy Draft'))
            ->icon('heroicon-o-clipboard-document')
            ->color('primary')
            ->extraAttributes(fn (ReviewReplyDraft $record): array => [
                'x-on:click' => self::copyDraftBrowserHandler($record),
            ])
            ->action(function (ReviewReplyDraft $record, ReviewReplyManualPublishService $service): void {
                $service->markCopied($record, auth()->user());

                Notification::make()
                    ->title(__('Draft copied. Open the original review and paste it manually.'))
                    ->success()
                    ->send();
            });
    }

    private static function openOriginalReviewAction(): Action
    {
        return Action::make('openOriginalReview')
            ->label(__('Open Original Review'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->url(fn (ReviewReplyDraft $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
            ->openUrlInNewTab()
            ->extraAttributes(['rel' => 'noopener noreferrer'])
            ->visible(fn (ReviewReplyDraft $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review));
    }

    private static function editDraftAction(): Action
    {
        return Action::make('editDraft')
            ->label(__('Edit Draft'))
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (): bool => self::canManageReviewDrafts())
            ->schema([
                Textarea::make('draft_text')
                    ->label(__('Draft'))
                    ->required()
                    ->maxLength(2000),
            ])
            ->fillForm(fn (ReviewReplyDraft $record): array => [
                'draft_text' => $record->draft_text,
            ])
            ->action(function (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data): void {
                $service->updateDraftText($record, auth()->user(), Filament::getTenant(), $data['draft_text']);
                $record->refresh();

                Notification::make()
                    ->title(__('Draft updated. Reopen Manual Reply to view the latest text.'))
                    ->success()
                    ->send();
            });
    }

    private static function copyDraftBrowserHandler(ReviewReplyDraft $record): string
    {
        return 'window.greplioCopyReviewReplyDraft('.Js::from((string) $record->draft_text).')';
    }

    /**
     * @return array<int, array{name: string, label: string, icon: string, color?: string, copies_draft?: bool, url?: string}>
     */
    public static function leadingQuickActionItems(ReviewReplyDraft $record): array
    {
        $safeOriginalReviewUrl = $record->review === null
            ? null
            : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review);

        return array_values(array_filter([
            ['name' => 'viewFullDraft', 'label' => __('View Full Draft'), 'icon' => 'heroicon-o-eye'],
            ['name' => 'copyDraft', 'label' => __('Copy Draft'), 'icon' => 'heroicon-o-clipboard-document', 'color' => 'primary', 'copies_draft' => true],
            $safeOriginalReviewUrl === null ? null : ['name' => 'openOriginalReview', 'label' => __('Open Original Review'), 'icon' => 'heroicon-o-arrow-top-right-on-square', 'url' => $safeOriginalReviewUrl],
            self::canManageReviewDrafts() ? ['name' => 'editDraft', 'label' => __('Edit Draft'), 'icon' => 'heroicon-o-pencil-square'] : null,
            self::canManageReviewDrafts() && ($record->status === ReviewReplyDraftStatus::APPROVED || $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH)
                ? ['name' => 'markManuallyPublished', 'label' => __('Mark Manually Published'), 'icon' => 'heroicon-o-check-circle', 'color' => 'success']
                : null,
            self::canManageReviewDrafts() && $record->publish_status !== ReviewReplyPublishStatus::READY_TO_PUBLISH
                ? ['name' => 'markReadyToPublish', 'label' => __('Mark Ready to Publish'), 'icon' => 'heroicon-o-paper-airplane']
                : null,
            self::canManageReviewDrafts() && $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH
                ? ['name' => 'unmarkReadyToPublish', 'label' => __('Unmark Ready'), 'icon' => 'heroicon-o-no-symbol']
                : null,
            self::canManageReviewDrafts() ? ['name' => 'blockPublish', 'label' => __('Block Publish'), 'icon' => 'heroicon-o-lock-closed'] : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::NEEDS_CHANGES
                ? ['name' => 'needsChanges', 'label' => __('Needs Changes'), 'icon' => 'heroicon-o-exclamation-triangle']
                : null,
            self::canManageReviewDrafts() ? ['name' => 'regenerate', 'label' => __('Regenerate Draft'), 'icon' => 'heroicon-o-arrow-path'] : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::APPROVED
                ? ['name' => 'approve', 'label' => __('Approve'), 'icon' => 'heroicon-o-hand-thumb-up']
                : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::REJECTED
                ? ['name' => 'reject', 'label' => __('Reject'), 'icon' => 'heroicon-o-x-circle']
                : null,
            self::canManageReviewDrafts() && $record->status === ReviewReplyDraftStatus::REJECTED
                ? ['name' => 'reset', 'label' => __('Reset to Draft'), 'icon' => 'heroicon-o-arrow-uturn-left']
                : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::NEEDS_APPROVAL
                ? ['name' => 'needsApproval', 'label' => __('Request Approval'), 'icon' => 'heroicon-o-shield-check']
                : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::ARCHIVED
                ? ['name' => 'archive', 'label' => __('Archive'), 'icon' => 'heroicon-o-archive-box']
                : null,
            self::canManageReviewDrafts() ? ['name' => 'viewEventHistory', 'label' => __('View Event History'), 'icon' => 'heroicon-o-clock'] : null,
        ]));
    }

    /**
     * @return array<int, mixed>
     */
    private static function manualReplySchema(): array
    {
        return [
            Placeholder::make('review')
                ->label(__('Review'))
                ->content(fn (ReviewReplyDraft $record): string => trim(implode("\n\n", [
                    __('Rating: :rating', [
                        'rating' => $record->review === null ? '-' : "{$record->review->rating}/{$record->review->rating_max}",
                    ]),
                    (string) ($record->review?->review_text ?: __('No review text available.')),
                    __('Status: :status', ['status' => str((string) $record->status)->headline()->toString()]),
                    __('Publish status: :status', ['status' => str((string) ($record->publish_status ?: ReviewReplyPublishStatus::NOT_READY))->headline()->toString()]),
                    __('Original review link: :status', [
                        'status' => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)
                            ? __('available from the row action')
                            : __('unavailable'),
                    ]),
                ]))),
            Textarea::make('full_draft_text')
                ->label(__('Reply Draft'))
                ->default(fn (ReviewReplyDraft $record): string => (string) $record->draft_text)
                ->disabled()
                ->rows(10)
                ->columnSpanFull(),
            Placeholder::make('manual_steps')
                ->label(__('Manual Steps'))
                ->content(implode("\n", [
                    __('1. Copy the approved draft.'),
                    __('2. Open the original review in Google.'),
                    __('3. Paste the reply manually.'),
                    __('4. Return to Greplio and mark it manually published.'),
                ])),
            Placeholder::make('safety_note')
                ->label(__('Safety Note'))
                ->content(__('Greplio does not post this reply to Google. You stay in control.')),
        ];
    }

    /**
     * @return array<int, Action>
     */
    private static function manualReplyModalActions(): array
    {
        return [
            self::copyDraftAction('copyDraftFromManualReply'),
            Action::make('openOriginalReviewFromManualReply')
                ->label(__('Open Original Review'))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn (ReviewReplyDraft $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
                ->openUrlInNewTab()
                ->extraAttributes(['rel' => 'noopener noreferrer'])
                ->visible(fn (ReviewReplyDraft $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)),
            Action::make('editDraftFromManualReply')
                ->label(__('Edit Draft'))
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => self::canManageReviewDrafts())
                ->schema([
                    Textarea::make('draft_text')
                        ->label(__('Draft'))
                        ->required()
                        ->maxLength(2000),
                ])
                ->fillForm(fn (ReviewReplyDraft $record): array => [
                    'draft_text' => $record->draft_text,
                ])
                ->action(function (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data): void {
                    $service->updateDraftText($record, auth()->user(), Filament::getTenant(), $data['draft_text']);
                    $record->refresh();

                    Notification::make()
                        ->title(__('Draft updated. Reopen Manual Reply to view the latest text.'))
                        ->success()
                        ->send();
                }),
            Action::make('markManuallyPublishedFromManualReply')
                ->label(__('Mark Manually Published'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (ReviewReplyDraft $record): bool => self::canManageReviewDrafts() && (
                    $record->status === ReviewReplyDraftStatus::APPROVED
                    || $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH
                ))
                ->requiresConfirmation()
                ->modalDescription(__('Confirm you already pasted this reply manually in Google. Greplio will only mark it as published locally.'))
                ->action(function (ReviewReplyDraft $record, ReviewReplyManualPublishService $service): void {
                    $service->markManuallyPublished($record, auth()->user());

                    Notification::make()
                        ->title(__('Reply marked manually published.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    private static function bulkNotification(string $title): void
    {
        Notification::make()
            ->title($title)
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewReplyDrafts::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['analysisResult', 'location', 'review', 'riskAlert', 'approvedByUser', 'rejectedByUser'])
            ->where('tenant_id', Filament::getTenant()->id);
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

        $count = ReviewReplyDraft::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationLabel(): string
    {
        return __('Reply Drafts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reply Drafts');
    }

    public static function getModelLabel(): string
    {
        return __('Reply Draft');
    }

    private static function canManageReviewDrafts(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }
}
