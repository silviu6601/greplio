<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\Location;
use App\Models\ReviewGrowthMaterial;
use App\Models\ReviewGrowthReminder;
use App\Services\LocationAccessService;
use App\Services\ReviewManager\ReviewGrowthService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class ReviewGrowth extends Page
{
    protected string $view = 'filament.dashboard.pages.review-growth';

    protected static ?string $slug = 'locations/{location}/review-growth';

    public int $locationId = 0;

    public string $reminderTitle = '';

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
        return __('Get More Reviews');
    }

    /** The page's own header is the single visible heading. */
    public function getHeading(): ?string
    {
        return null;
    }

    public function getSubheading(): ?string
    {
        return __('Neutral review invitations, printable QR materials and a separate record of scans.');
    }

    /**
     * @return Collection<int, ReviewGrowthMaterial>
     */
    public function materials(): Collection
    {
        return app(ReviewGrowthService::class)->materials($this->location());
    }

    /**
     * @return Collection<int, ReviewGrowthReminder>
     */
    public function reminders(): Collection
    {
        return app(ReviewGrowthService::class)->reminders($this->location());
    }

    public function scanCount(ReviewGrowthMaterial $material): int
    {
        return $material->scans()->count();
    }

    public function destination(): ?string
    {
        return app(ReviewGrowthService::class)->reviewDestination($this->location());
    }

    public function generateMaterial(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);

        try {
            app(ReviewGrowthService::class)->generateMaterial($location, auth()->user(), $type);
        } catch (\Throwable $exception) {
            $this->failNotification($exception);

            return;
        }

        Notification::make()->title(__('Material generated and ready to download.'))->success()->send();
    }

    public function createReminder(?int $materialId = null): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        app(ReviewGrowthService::class)->createReminder($location, auth()->user(), $materialId, $this->reminderTitle);
        $this->reminderTitle = '';
        Notification::make()->title(__('Staff reminder created.'))->success()->send();
    }

    public function snoozeReminder(int $reminderId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        $reminder = $this->ownedReminder($location, $reminderId);
        app(ReviewGrowthService::class)->snoozeReminder($reminder);
        Notification::make()->title(__('Reminder snoozed.'))->success()->send();
    }

    public function completeReminder(int $reminderId): void
    {
        $location = $this->location();
        abort_unless($this->canManage($location), 403);
        $reminder = $this->ownedReminder($location, $reminderId);
        app(ReviewGrowthService::class)->completeReminder($reminder);
        Notification::make()->title(__('Reminder completed.'))->success()->send();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function downloadUrl(ReviewGrowthMaterial $material, string $kind): string
    {
        $path = $kind === 'pdf' ? $material->pdf_path : $material->png_path;

        return $path !== null ? Storage::disk('public')->url($path) : '';
    }

    private function ownedReminder(Location $location, int $reminderId): ReviewGrowthReminder
    {
        return ReviewGrowthReminder::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->getKey())
            ->findOrFail($reminderId);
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
            ->title(__("I couldn't generate that material."))
            ->body(mb_substr($exception->getMessage(), 0, 300))
            ->danger()
            ->send();
    }
}
