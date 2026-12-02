<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Services\LocationAccessService;
use App\Services\ProfileGuard\ProfileGuardService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class ProfileGuard extends Page
{
    protected string $view = 'filament.dashboard.pages.profile-guard';

    protected static ?string $slug = 'locations/{location}/guard';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->location();
    }

    public function getTitle(): string
    {
        return __('Profile Guard');
    }

    public function getSubheading(): ?string
    {
        return __('Read-only checks for policy risk, conflicting information and unexpected profile changes.');
    }

    public function latestScan(): ?ProfileGuardScan
    {
        return $this->location()->profileGuardScans()->latest()->first();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManageLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function requestScan(): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        try {
            app(ProfileGuardService::class)->request($location, 'manual');
            Notification::make()->title(__("I'm checking the profile guard again."))->success()->send();
        } catch (\Throwable) {
            Notification::make()->title(__("I couldn't start the profile guard yet."))->danger()->send();
        }
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }
}
