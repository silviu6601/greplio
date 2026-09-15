<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyDrafts;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ViewReviewReplyDraft;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Schemas\ReviewReplyDraftInfolist;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Support\ReviewManagementLocationColumn;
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
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Throwable;

class ReviewReplyDraftResource extends Resource
{
    protected static ?string $model = ReviewReplyDraft::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 20;

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReviewReplyDraftInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ReviewManagementLocationColumn::make(),
                TextColumn::make('review.rating')
                    ->label(__('Rating'))
                    ->tooltip(__('Google star rating for the review.'))
                    ->state(fn (ReviewReplyDraft $record): string => $record->review === null ? '-' : "{$record->review->rating}/{$record->review->rating_max}")
                    ->sortable(),
                TextColumn::make('review.review_text')
                    ->label(__('Review'))
                    ->state(fn (ReviewReplyDraft $record): string => filled($record->review?->review_text)
                        ? (string) $record->review?->review_text
                        : __('No written review'))
                    ->limit(70)
                    ->tooltip(fn (ReviewReplyDraft $record): string => filled($record->review?->review_text)
                        ? str((string) $record->review?->review_text)->limit(300)->toString()
                        : __('No written review'))
                    ->searchable(),
                TextColumn::make('review_language_context')
                    ->label(__('Language'))
                    ->tooltip(fn (ReviewReplyDraft $record): string => match (true) {
                        $record->review === null => '',
                        filled($record->review->original_review_text) && $record->review->original_review_text !== $record->review->review_text => __('Original review: :lang (text used for reply). Google-translated preview shown in Review column.', ['lang' => strtoupper((string) ($record->review->original_language ?: $record->review->provider_review_language ?: '??'))]),
                        filled($record->review->provider_text_was_translated) && $record->review->provider_text_was_translated => __('Google translated this review. Reply language: :lang', ['lang' => strtoupper((string) ($record->review->reply_language ?: $record->review->original_language ?: 'en'))]),
                        default => __('Review and reply in: :lang', ['lang' => strtoupper((string) ($record->review->reply_language ?: $record->review->original_language ?: 'en'))]),
                    })
                    ->badge()
                    ->state(fn (ReviewReplyDraft $record): string => match (true) {
                        $record->review === null => '-',
                        filled($record->review->original_review_text) && $record->review->original_review_text !== $record->review->review_text => __('Reply: :lang (original)', ['lang' => strtoupper((string) ($record->review->reply_language ?: $record->review->original_language ?: '??'))]),
                        filled($record->review->provider_text_was_translated) && $record->review->provider_text_was_translated => __('Translated → :lang reply', ['lang' => strtoupper((string) ($record->review->reply_language ?: $record->review->original_language ?: 'en'))]),
                        default => strtoupper((string) ($record->review->reply_language ?: $record->review->original_language ?: 'en')),
                    })
                    ->color(fn (ReviewReplyDraft $record): string => match (true) {
                        filled($record->review?->original_review_text) && $record->review->original_review_text !== $record->review->review_text => 'warning',
                        filled($record->review?->provider_text_was_translated) && $record->review->provider_text_was_translated => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('original_language_reply_available')
                    ->label(__('Original Reply'))
                    ->badge()
                    ->color(fn (ReviewReplyDraft $record): string => 'info')
                    ->state(fn (ReviewReplyDraft $record): string => filled($record->original_language_reply_text)
                         ? self::originalLanguageDisplayName($record->review_language_code)
                         : '')
                    ->tooltip(fn (ReviewReplyDraft $record): string => filled($record->original_language_reply_text)
                         ? __('Original-language reply available: :lang', ['lang' => self::originalLanguageDisplayName($record->review_language_code)])
                         : '')
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('draft_text')
                    ->label(__('Suggested Reply'))
                    ->tooltip(fn (ReviewReplyDraft $record): string => filled($record->draft_text)
                          ? str((string) $record->draft_text)->limit(300)->toString()
                          : __('No suggested reply available yet.'))
                    ->state(fn (ReviewReplyDraft $record): string => $record->isGooglePublished()
                          ? __('[Greplio suggestion] ').(string) ($record->draft_text ?: '')
                          : (filled($record->draft_text) ? (string) $record->draft_text : ''))
                    ->limit(100)
                    ->searchable(),
                TextColumn::make('generation_source_label')
                    ->label(__('Reply Source'))
                    ->badge()
                    ->formatStateUsing(fn (ReviewReplyDraft $record): string => match ($record->resolvedGenerationSource()) {
                        'ai' => 'A.I.',
                        'fallback' => filled($record->review?->review_text) ? 'Fallback' : 'Template',
                        'manual' => 'Manual',
                        default => 'Legacy',
                    })
                    ->tooltip(fn (ReviewReplyDraft $record): string => match ($record->resolvedGenerationSource()) {
                        'ai' => __('AI-generated reply that passed quality checks.'),
                        'fallback' => filled($record->review?->review_text)
                            ? __('Fallback used after AI output failed quality checks.')
                            : __('Rating-only template — no AI generation needed for reviews without text.'),
                        'manual' => __('Manually edited or created reply.'),
                        'unknown' => __('Legacy or unknown generation source.'),
                        default => '',
                    })
                    ->color(fn (ReviewReplyDraft $record): string => match ($record->resolvedGenerationSource()) {
                        'ai' => 'success',
                        'fallback' => 'warning',
                        'manual' => 'info',
                        default => 'gray',
                    })
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                TextColumn::make('reply_status_label')
                    ->label(__('Reply Status'))
                    ->tooltip(fn (ReviewReplyDraft $record): string => match (true) {
                        $record->isGooglePublished() => __('Google owner reply is already live. The Greplio suggestion shown here is for quality comparison only.'),
                        $record->resolvedGenerationSource() === 'fallback' && filled($record->review?->review_text) => __('Fallback reply — AI output did not pass quality checks.'),
                        $record->resolvedGenerationSource() === 'fallback' => __('Rating-only template — no AI generation needed for reviews without text.'),
                        default => __('AI-generated reply suggestion ready for review.'),
                    })
                    ->badge()
                    ->color(fn (ReviewReplyDraft $record): string => match (true) {
                        $record->isGooglePublished() => 'success',
                        $record->resolvedGenerationSource() === 'ai' => 'success',
                        $record->resolvedGenerationSource() === 'fallback' => 'warning',
                        $record->resolvedGenerationSource() === 'manual' => 'info',
                        default => 'gray',
                    })
                    ->state(fn (ReviewReplyDraft $record): string => $record->replyStatusLabel())
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->tooltip(__('Shows the current review state for this AI-assisted suggested reply.'))
                    ->badge()
                    ->color(fn (string $state): string => self::draftStatusColor($state))
                    ->formatStateUsing(fn (string $state): string => self::draftStatusLabel($state))
                    ->sortable(),
                TextColumn::make('publish_status')
                    ->label(__('Publish Status'))
                    ->badge()
                    ->color(fn (?string $state): string => self::publishStatusColor($state))
                    ->formatStateUsing(fn (?string $state): string => $state === null ? __('Not Ready') : __(str($state)->headline()->toString()))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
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
                TextColumn::make('review.reviewed_at')
                    ->label(__('Reviewed At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        ReviewReplyDraftStatus::DRAFT => __('Ready'),
                        ReviewReplyDraftStatus::PENDING_REVIEW => __('Pending Review'),
                        ReviewReplyDraftStatus::NEEDS_APPROVAL => __('Ready'),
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
                ActionGroup::make([
                    ...self::primaryRowActions(),
                    ...self::secondaryRowActions(),
                    DeleteAction::make()
                        ->label(__('Delete Suggested Reply'))
                        ->visible(fn (ReviewReplyDraft $record): bool => auth()->user()?->can('delete', $record) ?? false),
                ])
                    ->label(__('Actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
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
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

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
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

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
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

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
                                if ($record->tenant_id !== Filament::getTenant()->id) {
                                    $skipped++;

                                    continue;
                                }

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
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->emptyStateHeading(__('No suggested replies yet'))
            ->emptyStateDescription(__('Suggested replies appear after reviews are synced and you generate them. Greplio does not post to Google automatically, and a person must review any reply before it is used.'))
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @return array<int, Action>
     */
    private static function primaryRowActions(): array
    {
        return [
            ViewAction::make(),
            self::copyDraftAction('copyDraft'),
            self::openOriginalReviewAction(),
            self::viewFullDraftAction(),
            self::editDraftAction(),
        ];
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
                ->modalDescription(__('Confirm you already pasted this reply manually in Google. If you edited the suggested reply here, save it first. Greplio will only mark it as published locally.'))
                ->action(function (ReviewReplyDraft $record, ReviewReplyManualPublishService $service): void {
                    $service->markManuallyPublished($record, auth()->user());

                    Notification::make()
                        ->title(__('Reply marked manually published.'))
                        ->success()
                        ->send();
                }),
            Action::make('markReadyToPublish')
                ->label(__('Mark Ready'))
                ->icon('heroicon-o-paper-airplane')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->publish_status !== ReviewReplyPublishStatus::READY_TO_PUBLISH && self::canManageReviewDrafts())
                ->requiresConfirmation()
                ->modalDescription(__('Publishing to Google is not enabled yet. This only marks the suggested reply ready.'))
                ->action(fn (ReviewReplyDraft $record, ReviewReplyPublishPreparationService $service) => $service->markReadyToPublish($record, auth()->user())),
            Action::make('unmarkReadyToPublish')
                ->label(__('Unmark Ready'))
                ->icon('heroicon-o-no-symbol')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH && self::canManageReviewDrafts())
                ->requiresConfirmation()
                ->modalDescription(__('Publishing to Google is not enabled yet. This only removes the ready marker.'))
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
                ->label(__('Regenerate Suggested Reply'))
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => self::canManageReviewDrafts())
                ->requiresConfirmation()
                ->modalDescription(__('Greplio prepares a new suggested reply in the background and replaces this draft when it is ready. Existing manual edits to this draft are recorded before they are replaced.'))
                ->action(function (ReviewReplyDraft $record, ReviewReplyDraftService $service): void {
                    $service->queueRegeneration($record, auth()->user(), Filament::getTenant());

                    Notification::make()
                        ->title(__('Suggested reply regeneration queued.'))
                        ->body(__('You will see the new suggested reply here when the background generation finishes.'))
                        ->success()
                        ->send();
                }),
            Action::make('approve')
                ->label(__('Mark Reviewed'))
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
                ->label(__('Reset to Ready'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->visible(fn (ReviewReplyDraft $record): bool => $record->status === ReviewReplyDraftStatus::REJECTED && self::canManageReviewDrafts())
                ->action(fn (ReviewReplyDraft $record, ReviewReplyDraftService $service) => $service->resetRejectedToDraft($record, auth()->user(), Filament::getTenant())),
            Action::make('needsApproval')
                ->label(__('Mark Ready'))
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
        return self::manualReplyAction('viewFullDraft', __('View Suggested Reply'), 'heroicon-o-eye');
    }

    private static function copyDraftAction(string $name): Action
    {
        return Action::make($name)
            ->label(__('Copy Suggested Reply'))
            ->icon('heroicon-o-clipboard-document')
            ->color('primary')
            ->extraAttributes(fn (ReviewReplyDraft $record): array => [
                'x-on:click' => self::copyDraftBrowserHandler($record),
            ])
            ->action(function (ReviewReplyDraft $record, ReviewReplyManualPublishService $service): void {
                $service->markCopied($record, auth()->user());

                Notification::make()
                    ->title(__('Suggested reply copied. Open the original review and paste it manually.'))
                    ->success()
                    ->send();
            });
    }

    private static function manualReplyAction(string $name, string $label, string $icon, ?string $color = null): Action
    {
        $action = Action::make($name)
            ->label($label)
            ->icon($icon)
            ->modalHeading(__('Manual Reply'))
            ->modalSubmitActionLabel(__('Save Suggested Reply'))
            ->modalCancelActionLabel(__('Cancel'))
            ->extraModalFooterActions(self::manualReplyModalActions())
            ->schema(self::manualReplySchema())
            ->fillForm(fn (ReviewReplyDraft $record): array => [
                'draft_text' => self::latestDraftText($record),
            ])
            ->action(function (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data): void {
                $latestDraft = self::latestDraft($record);

                if (! self::canInlineEditDraft($latestDraft)) {
                    Notification::make()
                        ->title(__('This suggested reply cannot be edited.'))
                        ->warning()
                        ->send();

                    return;
                }

                $service->updateDraftText($latestDraft, auth()->user(), Filament::getTenant(), (string) ($data['draft_text'] ?? ''));

                Notification::make()
                    ->title(__('Suggested reply updated.'))
                    ->success()
                    ->send();
            })
            ->successRedirectUrl(fn (): string => self::getUrl('index'));

        if ($color !== null) {
            $action->color($color);
        }

        return $action;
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

    private static function editDraftAction(string $name = 'editDraft'): Action
    {
        return Action::make($name)
            ->label(__('Edit Suggested Reply'))
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (): bool => self::canManageReviewDrafts())
            ->schema([
                Textarea::make('draft_text')
                    ->label(__('Suggested Reply'))
                    ->required()
                    ->maxLength(2000),
            ])
            ->fillForm(fn (ReviewReplyDraft $record): array => [
                'draft_text' => self::latestDraftText($record),
            ])
            ->action(function (ReviewReplyDraft $record, ReviewReplyDraftService $service, array $data): void {
                $service->updateDraftText($record, auth()->user(), Filament::getTenant(), $data['draft_text']);
                $record->refresh();

                Notification::make()
                    ->title(__('Suggested reply updated. The page will refresh with the latest suggestion.'))
                    ->success()
                    ->send();
            })
            ->successRedirectUrl(fn (): string => self::getUrl('index'));
    }

    private static function copyDraftBrowserHandler(ReviewReplyDraft $record): string
    {
        return 'window.greplioCopyReviewReplyDraft('.Js::from(self::latestDraftText($record)).')';
    }

    private static function replyDraftTextareaId(ReviewReplyDraft $record): string
    {
        return 'greplio-reply-draft-text-'.$record->id;
    }

    private static function latestDraft(ReviewReplyDraft $record): ReviewReplyDraft
    {
        return ReviewReplyDraft::query()
            ->whereKey($record->id)
            ->firstOrFail();
    }

    private static function latestDraftText(ReviewReplyDraft $record): string
    {
        return (string) self::latestDraft($record)->draft_text;
    }

    private static function originalLanguageDisplayName(?string $code): string
    {
        if ($code === null || $code === 'en') {
            return '';
        }

        $names = [
            'ro' => 'Română',
            'es' => 'Español',
            'fr' => 'Français',
            'de' => 'Deutsch',
            'it' => 'Italiano',
            'pt' => 'Português',
            'nl' => 'Nederlands',
            'pl' => 'Polski',
            'tr' => 'Türkçe',
            'el' => 'Ελληνικά',
            'ja' => '日本語',
            'ko' => '한국어',
            'zh' => '中文',
            'ar' => 'العربية',
        ];

        return $names[$code] ?? strtoupper($code);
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
            ['name' => 'viewFullDraft', 'label' => __('View Suggested Reply'), 'icon' => 'heroicon-o-eye'],
            ['name' => 'copyDraft', 'label' => __('Copy Suggested Reply'), 'icon' => 'heroicon-o-clipboard-document', 'color' => 'primary', 'copies_draft' => true],
            $safeOriginalReviewUrl === null ? null : ['name' => 'openOriginalReview', 'label' => __('Open Original Review'), 'icon' => 'heroicon-o-arrow-top-right-on-square', 'url' => $safeOriginalReviewUrl],
            self::canManageReviewDrafts() ? ['name' => 'editDraft', 'label' => __('Edit Suggested Reply'), 'icon' => 'heroicon-o-pencil-square'] : null,
            self::canManageReviewDrafts() && ($record->status === ReviewReplyDraftStatus::APPROVED || $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH)
                ? ['name' => 'markManuallyPublished', 'label' => __('Mark Manually Published'), 'icon' => 'heroicon-o-check-circle', 'color' => 'success']
                : null,
            self::canManageReviewDrafts() && $record->publish_status !== ReviewReplyPublishStatus::READY_TO_PUBLISH
                ? ['name' => 'markReadyToPublish', 'label' => __('Mark Ready'), 'icon' => 'heroicon-o-paper-airplane']
                : null,
            self::canManageReviewDrafts() && $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH
                ? ['name' => 'unmarkReadyToPublish', 'label' => __('Unmark Ready'), 'icon' => 'heroicon-o-no-symbol']
                : null,
            self::canManageReviewDrafts() ? ['name' => 'blockPublish', 'label' => __('Block Publish'), 'icon' => 'heroicon-o-lock-closed'] : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::NEEDS_CHANGES
                ? ['name' => 'needsChanges', 'label' => __('Needs Changes'), 'icon' => 'heroicon-o-exclamation-triangle']
                : null,
            self::canManageReviewDrafts() ? ['name' => 'regenerate', 'label' => __('Regenerate Suggested Reply'), 'icon' => 'heroicon-o-arrow-path'] : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::APPROVED
                ? ['name' => 'approve', 'label' => __('Approve'), 'icon' => 'heroicon-o-hand-thumb-up']
                : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::REJECTED
                ? ['name' => 'reject', 'label' => __('Reject'), 'icon' => 'heroicon-o-x-circle']
                : null,
            self::canManageReviewDrafts() && $record->status === ReviewReplyDraftStatus::REJECTED
                ? ['name' => 'reset', 'label' => __('Reset to Ready'), 'icon' => 'heroicon-o-arrow-uturn-left']
                : null,
            self::canManageReviewDrafts() && $record->status !== ReviewReplyDraftStatus::NEEDS_APPROVAL
                ? ['name' => 'needsApproval', 'label' => __('Mark Ready'), 'icon' => 'heroicon-o-shield-check']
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
                    __('Status: :status', ['status' => self::draftStatusLabel((string) self::latestDraft($record)->status)]),
                    __('Publish status: :status', ['status' => str((string) (self::latestDraft($record)->publish_status ?: ReviewReplyPublishStatus::NOT_READY))->headline()->toString()]),
                    __('Original review link: :status', [
                        'status' => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)
                            ? __('available from the row action')
                            : __('unavailable'),
                    ]),
                ]))),
            Textarea::make('draft_text')
                ->label(__('Suggested Reply'))
                ->required()
                ->maxLength(2000)
                ->readOnly(fn (ReviewReplyDraft $record): bool => ! self::canInlineEditDraft(self::latestDraft($record)))
                ->extraInputAttributes(fn (ReviewReplyDraft $record): array => [
                    'id' => self::replyDraftTextareaId($record),
                    'data-greplio-reply-draft-textarea' => 'true',
                ])
                ->rows(10)
                ->columnSpanFull(),
            Placeholder::make('copy_paste_reply')
                ->label(__('Copy/Paste Reply'))
                ->content(fn (ReviewReplyDraft $record): HtmlString => new HtmlString(view('filament.dashboard.review-reply-drafts.manual-reply-copy-field', [
                    'copyTextareaId' => self::replyDraftCopyTextareaId($record),
                    'draftText' => self::latestDraftText($record),
                    'editableTextareaId' => self::replyDraftTextareaId($record),
                ])->render()))
                ->columnSpanFull(),
            Placeholder::make('manual_steps')
                ->label(__('Manual Steps'))
                ->content(implode("\n", [
                    __('1. Review or edit the reply.'),
                    __('2. Save the suggested reply if you made changes.'),
                    __('3. Copy the reply from the Copy/Paste Reply field.'),
                    __('4. Open the original review in Google.'),
                    __('5. Paste the reply manually.'),
                    __('6. Return to Greplio and mark it manually published.'),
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
            Action::make('openOriginalReviewFromManualReply')
                ->label(__('Open Original Review'))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn (ReviewReplyDraft $record): ?string => $record->review === null ? null : app(ReviewOriginalUrlService::class)->safeUrlForReview($record->review))
                ->openUrlInNewTab()
                ->extraAttributes(['rel' => 'noopener noreferrer'])
                ->visible(fn (ReviewReplyDraft $record): bool => $record->review !== null && app(ReviewOriginalUrlService::class)->hasSafeUrl($record->review)),
            Action::make('markManuallyPublishedFromManualReply')
                ->label(__('Mark Manually Published'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (ReviewReplyDraft $record): bool => self::canManageReviewDrafts() && (
                    $record->status === ReviewReplyDraftStatus::APPROVED
                    || $record->publish_status === ReviewReplyPublishStatus::READY_TO_PUBLISH
                ))
                ->requiresConfirmation()
                ->modalDescription(__('Confirm you already pasted this reply manually in Google. If you edited the suggested reply here, save it first. Greplio will only mark it as published locally.'))
                ->action(function (ReviewReplyDraft $record, ReviewReplyManualPublishService $service): void {
                    $service->markManuallyPublished($record, auth()->user());

                    Notification::make()
                        ->title(__('Reply marked manually published.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    private static function replyDraftCopyTextareaId(ReviewReplyDraft $record): string
    {
        return 'greplio-reply-draft-copy-'.$record->id;
    }

    private static function bulkNotification(string $title): void
    {
        Notification::make()
            ->title($title)
            ->success()
            ->send();
    }

    private static function canInlineEditDraft(ReviewReplyDraft $draft): bool
    {
        return self::canManageReviewDrafts()
            && $draft->publish_status !== ReviewReplyPublishStatus::PUBLISHED
            && ! in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true);
    }

    private static function draftStatusColor(string $status): string
    {
        return match ($status) {
            ReviewReplyDraftStatus::APPROVED => 'success',
            ReviewReplyDraftStatus::PENDING_REVIEW,
            ReviewReplyDraftStatus::NEEDS_APPROVAL => 'warning',
            ReviewReplyDraftStatus::NEEDS_CHANGES,
            ReviewReplyDraftStatus::REJECTED => 'danger',
            ReviewReplyDraftStatus::ARCHIVED => 'gray',
            default => 'gray',
        };
    }

    private static function draftStatusLabel(string $status): string
    {
        return match ($status) {
            ReviewReplyDraftStatus::APPROVED => __('Ready'),
            ReviewReplyDraftStatus::ARCHIVED => __('Reviewed'),
            ReviewReplyDraftStatus::NEEDS_CHANGES,
            ReviewReplyDraftStatus::REJECTED => __('Needs edit'),
            ReviewReplyDraftStatus::PENDING_REVIEW,
            ReviewReplyDraftStatus::NEEDS_APPROVAL,
            ReviewReplyDraftStatus::DRAFT => __('Ready'),
            default => __(str($status)->headline()->toString()),
        };
    }

    private static function publishStatusColor(?string $status): string
    {
        return match ($status ?: ReviewReplyPublishStatus::NOT_READY) {
            ReviewReplyPublishStatus::PUBLISHED => 'success',
            ReviewReplyPublishStatus::READY_TO_PUBLISH => 'info',
            ReviewReplyPublishStatus::NOT_READY => 'warning',
            ReviewReplyPublishStatus::PUBLISH_BLOCKED,
            ReviewReplyPublishStatus::FAILED => 'danger',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewReplyDrafts::route('/'),
            'view' => ViewReviewReplyDraft::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['analysisResult', 'location', 'review', 'riskAlert', 'approvedByUser', 'rejectedByUser'])
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageReviewDrafts();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageReviewDrafts();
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
        return __('More');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $count = ReviewReplyDraft::query()
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query))
            ->where('status', ReviewReplyDraftStatus::NEEDS_APPROVAL)
            ->whereDoesntHave('review', fn ($r) => $r->where('has_owner_answer', true)->orWhere('is_answered', true)->orWhereNotNull('owner_answer')->orWhereNotNull('owner_reply_text'))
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
