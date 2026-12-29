<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\TableStandard;
use App\Models\BusinessReview;
use App\Models\BusinessReviewImport;
use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\ReviewManager\ReviewCenterService;
use App\Services\ReviewManager\ReviewContentService;
use App\Services\ReviewManager\ReviewIngestionService;
use App\Services\ReviewManager\ReviewReplyService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReviewCenter extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.dashboard.pages.review-center';

    protected static ?string $slug = 'locations/{location}/reviews';

    public int $locationId = 0;

    /** @var array<int, string> */
    public array $replyDrafts = [];

    /** @var array<string, mixed>|null */
    public ?array $submissionPreview = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
    }

    public function getTitle(): string
    {
        return __('Reviews');
    }

    public function getSubheading(): ?string
    {
        return __('I read your reviews and prepare replies for you to approve. Nothing is published automatically.');
    }

    /** When reviews were last read successfully, or null when that has never happened. */
    public function lastSyncedAt(): ?Carbon
    {
        $location = $this->location();
        $at = $location->businessReviewImports()->where('status', 'completed')->max('completed_at')
            ?? $location->businessReviews()->max('last_synced_at');

        return $at === null ? null : Carbon::parse($at);
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        return app(ReviewCenterService::class)->overview($this->location());
    }

    /**
     * @return Collection<int, BusinessReview>
     */
    public function inbox(): Collection
    {
        return app(ReviewCenterService::class)->inbox($this->location());
    }

    /**
     * @return array<string, mixed>
     */
    public function themes(): array
    {
        return app(ReviewCenterService::class)->themes($this->location());
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function suggestions(): Collection
    {
        return app(ReviewContentService::class)->suggestions($this->location());
    }

    public function table(Table $table): Table
    {
        $statuses = collect(['unanswered', 'awaiting_approval', 'approved', 'deferred', 'rejected', 'requires_information', 'manual_handling', 'submitted', 'verified'])
            ->mapWithKeys(fn (string $status): array => [$status => __($this->replyStatusLabel($status))])->all();
        $manages = fn (): bool => $this->canManage($this->location());
        $mayDraft = fn (BusinessReview $record): bool => $manages() && ! $record->owner_reply && in_array($record->reply_status, ['unanswered', 'rejected', 'deferred', 'requires_information'], true);
        $is = fn (BusinessReview $record, array $in): bool => $manages() && in_array($record->reply_status, $in, true);

        return TableStandard::apply($table)
            ->query(fn () => $this->location()->businessReviews()->getQuery())
            ->defaultSort('review_created_at', 'desc')
            ->columns([
                TextColumn::make('rating')->label(__('Rating'))->sortable()->suffix(' ★')->placeholder(__('No rating')),
                TextColumn::make('text')->label(__('Review'))->wrap()->limit(110)->searchable()->placeholder(__('Rating only')),
                TextColumn::make('review_created_at')->label(__('Date'))->date()->sortable()->placeholder(__('Unknown')),
                TextColumn::make('reply_status')->label(__('Reply'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => $statuses[$state] ?? $this->replyStatusLabel($state))
                    ->color(fn (string $state): string => in_array($state, ['approved', 'submitted', 'verified'], true) ? 'success' : ($state === 'awaiting_approval' ? 'warning' : 'gray')),
                TextColumn::make('sensitivity')->label(__('Care'))->badge()
                    ->formatStateUsing(fn (string $state): string => $this->sensitivityLabel($state))
                    ->color(fn (BusinessReview $record): string => $record->attention_required ? 'danger' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('rating')->label(__('Rating'))->options([5 => '5 ★', 4 => '4 ★', 3 => '3 ★', 2 => '2 ★', 1 => '1 ★']),
                SelectFilter::make('reply_status')->label(__('Reply'))
                    ->options(fn (): array => $this->location()->businessReviews()->distinct()->pluck('reply_status')
                        ->mapWithKeys(fn (string $status): array => [$status => $statuses[$status] ?? $this->replyStatusLabel($status)])->all()),
                TernaryFilter::make('attention_required')->label(__('Needs attention')),
            ])
            ->recordActions([
                Action::make('prepare')->label(__('Prepare reply'))->icon('heroicon-o-pencil-square')->link()
                    ->visible($mayDraft)->action(fn (BusinessReview $record) => $this->draftReply($record->id)),
                Action::make('approve')->label(__('Approve reply'))->icon('heroicon-o-check-circle')->link()
                    ->visible(fn (BusinessReview $record): bool => $is($record, ['awaiting_approval']))
                    ->requiresConfirmation()->modalHeading(__('Approve this reply?'))
                    ->modalDescription(fn (BusinessReview $record): string => (string) $record->suggested_reply)
                    ->action(fn (BusinessReview $record) => $this->approveReply($record->id)),
                Action::make('open')->label(__('Open'))->icon('heroicon-o-eye')->link()->color('gray')
                    ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))->modalHeading(__('Review'))
                    ->modalContent(fn (BusinessReview $record): View => view('filament.dashboard.pages.partials.review-details', ['review' => $record])),
                ActionGroup::make([
                    Action::make('edit')->label(__('Edit reply'))->icon('heroicon-o-pencil')
                        ->visible(fn (BusinessReview $record): bool => ! $record->owner_reply && $is($record, ['awaiting_approval', 'approved', 'deferred']))
                        ->fillForm(fn (BusinessReview $record): array => ['reply' => $record->suggested_reply])
                        ->schema([Textarea::make('reply')->label(__('Reply'))->required()->rows(5)])
                        ->modalSubmitActionLabel(__('Save'))
                        ->action(function (BusinessReview $record, array $data): void {
                            $this->replyDrafts[$record->id] = $data['reply'];
                            $this->editReply($record->id);
                        }),
                    Action::make('preview')->label(__('Preview publishing'))->icon('heroicon-o-document-magnifying-glass')
                        ->visible(fn (BusinessReview $record): bool => $is($record, ['approved']))
                        ->action(fn (BusinessReview $record) => $this->submitReply($record->id)),
                    Action::make('later')->label(__('Later'))->icon('heroicon-o-clock')
                        ->visible(fn (BusinessReview $record): bool => $is($record, ['awaiting_approval', 'approved']))
                        ->action(fn (BusinessReview $record) => $this->deferReply($record->id)),
                    Action::make('manual')->label(__('Manual handling'))->icon('heroicon-o-hand-raised')
                        ->visible(fn (BusinessReview $record): bool => $manages() && $record->attention_required && $record->reply_status !== 'manual_handling')
                        ->action(fn (BusinessReview $record) => $this->markManual($record->id)),
                    Action::make('reject')->label(__('Reject reply'))->icon('heroicon-o-x-mark')->color('danger')->requiresConfirmation()
                        ->visible(fn (BusinessReview $record): bool => $is($record, ['awaiting_approval', 'approved']))
                        ->action(fn (BusinessReview $record) => $this->rejectReply($record->id)),
                ])->label(__('More actions')),
            ])
            ->toolbarActions([
                BulkAction::make('laterSelected')->label(__('Save for later'))->icon('heroicon-o-clock')->visible($manages)->deselectRecordsAfterCompletion()
                    ->action(function (\Illuminate\Database\Eloquent\Collection $records): void {
                        $waiting = $records->whereIn('reply_status', ['awaiting_approval', 'approved']);
                        $waiting->each(fn (BusinessReview $record) => app(ReviewReplyService::class)->defer($this->ownedReview($this->location(), $record->id), auth()->user()));
                        Notification::make()->title(trans_choice(':count reply saved for later.|:count replies saved for later.', $waiting->count()))->success()->send();
                    }),
            ])
            ->checkIfRecordIsSelectableUsing(fn (BusinessReview $record): bool => in_array($record->reply_status, ['awaiting_approval', 'approved'], true))
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No reviews to show')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, fn (): string => $this->emptyReason()));
    }

    private function emptyReason(): string
    {
        $location = $this->location();
        $syncedAt = $this->lastSyncedAt();

        return match (true) {
            $location->businessReviews()->exists() => __('Change the search or filters.'),
            $syncedAt !== null => __('Google returned no reviews when I last checked on :date.', ['date' => $syncedAt->isoFormat('LL')]),
            $this->importPending() => __('I am still importing your reviews from Google. Synchronize again in a few minutes.'),
            $location->isGoogleConnected() => __('I have not synchronized your reviews yet.'),
            default => __('Connect Google to see your reviews here.'),
        };
    }

    public function analyzeThemes(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        if ((app(ReviewCenterService::class)->themes($location, analyze: true)['status'] ?? null) !== 'available') {
            Notification::make()->title(__("I couldn't read the themes just now."))->body(__('Please try again later.'))->danger()->send();
        }
    }

    public function syncReviews(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            $import = app(ReviewIngestionService::class)->synchronize($location);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        match ($import->status) {
            'completed' => Notification::make()->title(__('Review synchronization finished.'))
                ->body(__(':count reviews are current.', ['count' => $location->businessReviews()->count()]))->success()->send(),
            'failed' => Notification::make()->title(__("I couldn't import your reviews."))
                ->body(__('Please try again later.'))->danger()->send(),
            default => Notification::make()->title(__('I asked Google for your reviews.'))
                ->body(__('This can take a few minutes. Synchronize again to check.'))->info()->send(),
        };
    }

    public function importPending(): bool
    {
        return $this->location()->businessReviewImports()->whereIn('status', BusinessReviewImport::UNFINISHED)->exists();
    }

    public function draftReply(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ReviewReplyService::class)->draft($this->ownedReview($location, $reviewId), auth()->user());
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('I prepared a reply for your review.'))->success()->send();
    }

    public function editReply(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ReviewReplyService::class)->edit($this->ownedReview($location, $reviewId), auth()->user(), (string) ($this->replyDrafts[$reviewId] ?? ''));
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Reply saved for a fresh review.'))->success()->send();
    }

    public function approveReply(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ReviewReplyService::class)->approve($this->ownedReview($location, $reviewId), auth()->user());
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Reply approved. Nothing has been sent to Google.'))->success()->send();
    }

    public function rejectReply(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ReviewReplyService::class)->reject($this->ownedReview($location, $reviewId), auth()->user());
        Notification::make()->title(__('Reply rejected.'))->success()->send();
    }

    public function deferReply(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ReviewReplyService::class)->defer($this->ownedReview($location, $reviewId), auth()->user());
        Notification::make()->title(__('Saved for later.'))->success()->send();
    }

    public function markManual(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ReviewReplyService::class)->markManual($this->ownedReview($location, $reviewId), auth()->user());
        Notification::make()->title(__('Marked for manual handling.'))->success()->send();
    }

    public function submitReply(int $reviewId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            $this->submissionPreview = app(ReviewReplyService::class)->submit($this->ownedReview($location, $reviewId), auth()->user());
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Publishing preview prepared. Nothing was sent to Google.'))->success()->send();
    }

    public function generateContent(string $key): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ReviewContentService::class)->generate($location, auth()->user(), $key);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('I prepared a useful post from an anonymized review theme.'))->success()->send();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function replyStatusLabel(string $status): string
    {
        return str_replace('_', ' ', ucfirst($status));
    }

    public function sensitivityLabel(string $level): string
    {
        return match ($level) {
            'sensitive' => __('Sensitive review'),
            'manual' => __('Manual handling recommended'),
            default => __('Routine'),
        };
    }

    private function ownedReview(Location $location, int $reviewId): BusinessReview
    {
        return BusinessReview::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->findOrFail($reviewId);
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }

    private function failNotification(\Throwable $exception): void
    {
        Notification::make()
            ->title(__("I couldn't complete that review action."))
            ->body(mb_substr($exception->getMessage(), 0, 300))
            ->danger()
            ->send();
    }
}
