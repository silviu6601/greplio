<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Models\BusinessAiState;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\LocationManagementService;
use App\Services\LocationOnboardingService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class Dashboard extends Page
{
    protected string $view = 'filament.dashboard.pages.welcome';

    public ?string $connectionError = null;

    public function removeLocationAction(): Action
    {
        return Action::make('removeLocation')
            ->label(__('Remove location'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Remove this location?'))
            ->modalDescription(__('Removing this location from Greplio does not delete its public Google Business Profile. It removes the Greplio connection, assigned access, and any scheduled posts managed through Greplio.'))
            ->modalIcon('heroicon-o-trash')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Remove location'))
            ->action(function (array $arguments): void {
                $this->removeLocation((int) $arguments['locationId']);
            });
    }

    public function cancelOnboardingAction(): Action
    {
        return Action::make('cancelOnboarding')
            ->label(__('Cancel setup'))
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Cancel this location setup?'))
            ->modalDescription(__('This keeps your Greplio workspace. It removes the unfinished Google setup and any isolated provider team created for it.'))
            ->modalIcon('heroicon-o-x-mark')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Cancel setup'))
            ->action(function (array $arguments): void {
                $this->cancelOnboarding((int) $arguments['onboardingId']);
            });
    }

    public function disconnectGoogleAction(): Action
    {
        return Action::make('disconnectGoogle')
            ->label(__('Disconnect Google'))
            ->icon('heroicon-o-link-slash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Disconnect Google Business Profile?'))
            ->modalDescription(__('This does not delete the public Google Business Profile. It removes the Greplio connection and any scheduled posts for this account from bundle.social. You can reconnect later.'))
            ->modalIcon('heroicon-o-link-slash')
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Disconnect Google'))
            ->action(function (array $arguments): void {
                $this->disconnectGoogle((int) $arguments['locationId']);
            });
    }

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

    public function connectGoogleBusiness(): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        abort_unless(app(LocationAccessService::class)->canCreate(auth()->user(), $tenant), 403);

        $connectionService = app(GoogleBusinessConnectionService::class);
        $this->connectionError = null;

        if (! $connectionService->isConfigured()) {
            $this->connectionError = __('I can\'t connect to Google yet. Please ask your Greplio administrator to finish the setup.');

            return;
        }

        $onboardingService = app(LocationOnboardingService::class);
        $onboarding = $onboardingService->start(auth()->user(), $tenant);

        try {
            $url = $onboardingService->connectUrl(
                $onboarding,
                auth()->user(),
                $connectionService->callbackUrl($onboarding, $tenant),
            );
        } catch (BundleSocialException) {
            $connectionService->markOnboardingError($onboarding);
            $this->connectionError = __("I couldn't start the Google connection. Please try again in a moment.");

            return;
        }

        $this->redirect($url);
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

        if ($location === null) {
            Notification::make()
                ->title(__('This location has already been removed.'))
                ->success()
                ->send();

            return;
        }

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

        // The header and Home link may still point at the removed business.
        $this->redirect(static::getUrl());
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

    /**
     * @return array{state: ?BusinessAiState, plan: ?BusinessGrowthPlan, request: ?BusinessRequest}
     */
    public function businessManagerSnapshot(Location $location): array
    {
        $state = app(BusinessContextService::class)->state($location);
        $plan = $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();
        $request = $location->businessRequests()->where('status', 'pending')->latest()->first();

        return ['state' => $state, 'plan' => $plan, 'request' => $request];
    }

    /**
     * The dashboard card reads the Business AI assessment, while the profile page
     * reads ProfileAudit. Reconcile the two signals so a failed assessment does
     * not hide an already-completed profile review.
     */
    public function hasCompletedProfileAudit(Location $location): bool
    {
        return $location->profileAudits()
            ->whereIn('status', ['completed', 'completed_partial'])
            ->exists();
    }

    public function customerManagerMessage(?BusinessGrowthPlan $plan): string
    {
        if (! $plan instanceof BusinessGrowthPlan) {
            return __("I've reviewed your Google Business Profile. I don't have a new finding to share yet.");
        }

        $actionKey = (string) data_get($plan->next_action, 'action_key', '');

        return match ($actionKey) {
            'confirm_primary_category' => __("I've reviewed your Google Business Profile. Could you confirm the main category for your business?"),
            'confirm_services' => __("I've reviewed your Google Business Profile. Could you confirm the main services customers should see?"),
            'confirm_opening_hours' => __("I've reviewed your Google Business Profile. Could you confirm your regular and holiday opening hours?"),
            'confirm_business_description' => __("I've reviewed your Google Business Profile. Could you confirm what your business does and who it helps?"),
            'upload_business_photo' => __("I've reviewed your Google Business Profile. Could you send me a real photo of your business that you're authorized to use?"),
            default => __("I've reviewed your Google Business Profile. I haven't found a priority change that is worth asking you to make right now."),
        };
    }

    public function retryBusinessAssessment(int $locationId): void
    {
        $location = $this->manageableLocation($locationId);

        try {
            app(BusinessAssessmentService::class)->request($location, 'manual');
        } catch (\Throwable) {
            Notification::make()
                ->title(__("I couldn't start that review right now."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__("I'm reviewing this business again."))
            ->success()
            ->send();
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

    private function removableLocation(int $id): ?Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->find($id);

        if ($location === null) {
            return null;
        }

        abort_unless(app(LocationAccessService::class)->canRemove(auth()->user(), $location), 403);

        return $location;
    }
}
