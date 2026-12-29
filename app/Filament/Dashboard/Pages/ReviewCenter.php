<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\BusinessReview;
use App\Models\BusinessReviewImport;
use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\ReviewManager\ReviewCenterService;
use App\Services\ReviewManager\ReviewContentService;
use App\Services\ReviewManager\ReviewIngestionService;
use App\Services\ReviewManager\ReviewReplyService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReviewCenter extends Page
{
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
