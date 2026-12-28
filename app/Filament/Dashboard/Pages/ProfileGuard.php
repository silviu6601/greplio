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
        return __('Profile Protection');
    }

    /** The page's own header is the single visible heading. */
    public function getHeading(): ?string
    {
        return null;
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

    public function resolveFinding(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $scan = $this->latestScan();
        abort_if($scan === null, 404);
        app(ProfileGuardService::class)->resolve($scan, $type);
        Notification::make()->title(__('Finding resolved.'))->success()->send();
    }

    public function snoozeFinding(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $scan = $this->latestScan();
        abort_if($scan === null, 404);
        app(ProfileGuardService::class)->snooze($scan, $type);
        Notification::make()->title(__('Finding snoozed.'))->success()->send();
    }

    public function dismissFinding(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $scan = $this->latestScan();
        abort_if($scan === null, 404);
        app(ProfileGuardService::class)->dismiss($scan, $type, 'Dismissed by the location manager.');
        Notification::make()->title(__('Finding dismissed.'))->success()->send();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolutionFor(array $finding): ?array
    {
        $scan = $this->latestScan();

        return $scan?->resolutions[$finding['type']] ?? null;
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
