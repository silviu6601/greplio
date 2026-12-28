<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\BusinessContentItem;
use App\Models\Location;
use App\Models\PhotoRequest;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ContentManager\PhotoRequestService;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class ContentManager extends Page
{
    protected string $view = 'filament.dashboard.pages.content-manager';

    protected static ?string $slug = 'locations/{location}/content';

    public int $locationId = 0;

    public string $articleTopic = '';

    public string $articleService = '';

    public string $photoRequestText = '';

    public string $scheduleFor = '';

    /** @var array<string, mixed> */
    public array $offerInput = [];

    /** @var array<string, mixed> */
    public array $eventInput = [];

    /** @var array<string, mixed>|null */
    public ?array $dryRun = null;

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
        return __('Posts & Calendar');
    }

    /** The page's own header is the single visible heading. */
    public function getHeading(): ?string
    {
        return null;
    }

    public function getSubheading(): ?string
    {
        return __('Useful posts, articles and requests chosen from what I learned about this business.');
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function topics(): Collection
    {
        return app(ContentManagerService::class)->topics($this->location());
    }

    /**
     * @return Collection<int, BusinessContentItem>
     */
    public function items(): Collection
    {
        return $this->location()->businessContentItems()->latest('updated_at')->limit(50)->get();
    }

    /**
     * @return Collection<int, PhotoRequest>
     */
    public function photoRequests(): Collection
    {
        return $this->location()->photoRequests()->latest('updated_at')->limit(25)->get();
    }

    public function generate(?int $opportunityId = null): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            $item = app(ContentManagerService::class)->generateDraft($location, auth()->user(), $opportunityId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()
            ->title($item->wasRecentlyCreated ? __('I prepared this post for your review.') : __('This post is already in your queue.'))
            ->success()
            ->send();
    }

    public function generateArticle(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->generateArticle(
                $location,
                auth()->user(),
                trim($this->articleTopic),
                trim($this->articleService),
            );
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->articleTopic = '';
        $this->articleService = '';
        Notification::make()->title(__('I prepared the article brief and draft for your review.'))->success()->send();
    }

    public function prepareOffer(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->prepareOffer($location, auth()->user(), $this->offerInput);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->offerInput = [];
        Notification::make()->title(__('Offer saved for review. Nothing will be published without approval.'))->success()->send();
    }

    public function prepareEvent(): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->prepareEvent($location, auth()->user(), $this->eventInput);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->eventInput = [];
        Notification::make()->title(__('Event saved for review. Nothing will be published without approval.'))->success()->send();
    }

    public function requestPhoto(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            $item = app(ContentManagerService::class)->requestPhoto($location, auth()->user(), $this->photoRequestText, $contentId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->photoRequestText = '';
        $url = data_get($item->media_request, 'upload_url');
        Notification::make()
            ->title(__('I asked for the photo and kept this post pending.'))
            ->body($url ? __('Upload link:').' '.$url : '')
            ->success()
            ->send();
    }

    public function approvePhoto(int $photoId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(PhotoRequestService::class)->approve($location, auth()->user(), $photoId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Photograph approved for reuse.'))->success()->send();
    }

    public function rejectPhoto(int $photoId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(PhotoRequestService::class)->reject($location, auth()->user(), $photoId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Photograph rejected.'))->success()->send();
    }

    public function approve(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->approve($location, auth()->user(), $contentId);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Approved. It is stored safely and remains unpublished. External publishing is not available yet.'))->success()->send();
    }

    public function reject(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ContentManagerService::class)->reject($location, auth()->user(), $contentId);
        Notification::make()->title(__('Rejected and remembered. I will not suggest this topic again without new evidence.'))->success()->send();
    }

    public function defer(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ContentManagerService::class)->defer($location, auth()->user(), $contentId);
        Notification::make()->title(__('Saved for later.'))->success()->send();
    }

    public function cancel(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ContentManagerService::class)->cancel($location, auth()->user(), $contentId);
        Notification::make()->title(__('Cancelled.'))->success()->send();
    }

    public function schedule(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ContentManagerService::class)->schedule($location, auth()->user(), $contentId, $this->scheduleFor);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        $this->scheduleFor = '';
        Notification::make()->title(__('Scheduled in Greplio. No provider has received it yet.'))->success()->send();
    }

    public function showDryRun(int $contentId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        $item = $this->items()->firstWhere('id', $contentId);
        abort_if(! $item instanceof BusinessContentItem, 404);
        $this->dryRun = app(ContentManagerService::class)->dryRunPayload($item);
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function contentTypeLabel(string $type): string
    {
        return match ($type) {
            'gbp_post' => __('Google post'),
            'educational_post' => __('Educational post'),
            'website_brief' => __('Website brief'),
            'website_article' => __('Website article'),
            'offer' => __('Offer'),
            'event' => __('Event'),
            'photo_request' => __('Photo request'),
            default => ucfirst(str_replace('_', ' ', $type)),
        };
    }

    public function statusLabel(string $status): string
    {
        return str_replace('_', ' ', ucfirst($status));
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
            ->title(__("I couldn't prepare that content."))
            ->body(mb_substr($exception->getMessage(), 0, 300))
            ->danger()
            ->send();
    }
}
