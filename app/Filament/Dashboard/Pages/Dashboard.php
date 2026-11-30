<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\LocationManagementService;
use App\Services\LocationOnboardingService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class Dashboard extends Page
{
    protected string $view = 'filament.dashboard.pages.welcome';

    public function getTitle(): string
    {
        return __('Welcome to Greplio!');
    }

    /**
     * The welcome card owns the single visible heading.
     */
    public function getHeading(): ?string
    {
        return null;
    }

    public function addFirstLocation(): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        abort_unless(app(LocationAccessService::class)->canCreate(auth()->user(), $tenant), 403);

        $this->redirect(AddLocation::getUrl([], true, 'dashboard', Filament::getTenant()));
    }

    /**
     * @return Collection<int, Location>
     */
    public function locations(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return app(LocationAccessService::class)
            ->visibleLocations(auth()->user(), $tenant)
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, LocationOnboarding>
     */
    public function pendingOnboardings(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return app(LocationOnboardingService::class)->pendingFor(auth()->user(), $tenant);
    }

    public function resumeOnboarding(): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        abort_unless(app(LocationAccessService::class)->canCreate(auth()->user(), $tenant), 403);

        $this->redirect(AddLocation::getUrl([], true, 'dashboard', $tenant));
    }

    public function cancelOnboarding(int $id): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $service = app(LocationOnboardingService::class);

        try {
            $service->cancel($service->findForUser($id, auth()->user(), $tenant), auth()->user());
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't cancel that location setup yet."))
                ->body(__('Please try again in a moment, or continue the setup.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Location setup cancelled'))
            ->success()
            ->send();
    }

    public function disconnectGoogle(int $id): void
    {
        $location = $this->manageableLocation($id);

        try {
            app(GoogleBusinessConnectionService::class)->disconnect($location);
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't disconnect Google yet."))
                ->body(__('Please try again in a moment. The location has not been changed.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Google disconnected'))
            ->body(__('The location is still in Greplio. You can reconnect it whenever you are ready.'))
            ->success()
            ->send();
    }

    public function removeLocation(int $id): void
    {
        $location = $this->removableLocation($id);

        try {
            app(LocationManagementService::class)->remove($location);
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't remove that location yet."))
                ->body(__('Please try again in a moment. The location has not been changed.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Location removed'))
            ->success()
            ->send();
    }

    public function canCreateLocation(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && app(LocationAccessService::class)->canCreate(auth()->user(), $tenant);
    }

    public function canManageAssignments(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && app(LocationAccessService::class)->canManageAssignments(auth()->user(), $tenant);
    }

    public function canManageLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function canRemoveLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canRemove(auth()->user(), $location);
    }

    private function manageableLocation(int $id): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->findOrFail($id);
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        return $location;
    }

    private function removableLocation(int $id): Location
    {
        $location = $this->manageableLocation($id);
        abort_unless(app(LocationAccessService::class)->canRemove(auth()->user(), $location), 403);

        return $location;
    }
}
