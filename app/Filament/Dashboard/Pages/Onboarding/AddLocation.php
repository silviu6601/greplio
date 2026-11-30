<?php

namespace App\Filament\Dashboard\Pages\Onboarding;

use App\Constants\LocationOnboardingStatus;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationOnboardingService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class AddLocation extends Page
{
    protected string $view = 'filament.dashboard.pages.onboarding.add-location';

    protected static ?string $slug = 'onboarding/location';

    public int $onboardingId = 0;

    /** @var array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}> */
    public array $channels = [];

    public bool $providerConfigured = false;

    public string $onboardingStatus = LocationOnboardingStatus::STARTED->value;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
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
            ->action(function (): void {
                $this->cancel(app(LocationOnboardingService::class));
            });
    }

    public function mount(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $onboarding = $onboardingService->start(auth()->user(), $tenant);
        $this->onboardingId = $onboarding->getKey();
        $this->onboardingStatus = $onboarding->statusEnum()->value;
        $this->providerConfigured = app(GoogleBusinessConnectionService::class)->isConfigured();

        $channels = session("google_business_onboarding_{$this->onboardingId}_channels", []);
        $this->channels = is_array($channels)
            ? array_values(array_filter($channels, 'is_array'))
            : [];

        $error = session("google_business_onboarding_{$this->onboardingId}_error");

        if (is_string($error) && $error !== '') {
            Notification::make()
                ->title(__("I couldn't reach Google just now."))
                ->body($error)
                ->warning()
                ->send();
        }
    }

    public function getTitle(): string
    {
        return __('Add a location');
    }

    public function getSubheading(): ?string
    {
        return __("I'll find your business details on Google, so you don't need to enter them manually.");
    }

    public function connect(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $onboarding = $this->onboarding($tenant);
        $service = app(GoogleBusinessConnectionService::class);

        if (! $service->isConfigured()) {
            Notification::make()
                ->title(__("I can't connect to Google yet."))
                ->body(__('Please ask your Greplio administrator to finish the Google connection setup.'))
                ->warning()
                ->send();

            return;
        }

        try {
            $url = $onboardingService->connectUrl(
                $onboarding,
                auth()->user(),
                route('onboarding.google.callback', [
                    'tenant' => $tenant->uuid,
                    'onboarding' => $onboarding->getKey(),
                ]),
            );
            $this->onboardingStatus = $onboarding->refresh()->statusEnum()->value;
        } catch (BundleSocialException) {
            $service->markOnboardingError($onboarding);
            $this->onboardingStatus = LocationOnboardingStatus::ERROR->value;

            Notification::make()
                ->title(__("I couldn't start the Google connection."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        $this->redirect($url);
    }

    public function checkConnection(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $onboarding = $this->onboarding($tenant);

        if (! app(GoogleBusinessConnectionService::class)->isConfigured()) {
            Notification::make()
                ->title(__("I can't connect to Google yet."))
                ->body(__('Please ask your Greplio administrator to finish the Google connection setup.'))
                ->warning()
                ->send();

            return;
        }

        try {
            $this->channels = $onboardingService->channels($onboarding, auth()->user());
            $this->onboardingStatus = $onboarding->refresh()->statusEnum()->value;
        } catch (BundleSocialException) {
            $this->onboardingStatus = LocationOnboardingStatus::ERROR->value;
            Notification::make()
                ->title(__("I couldn't reach Google just now."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title($this->channels === []
                ? __("I haven't found a connected Google profile yet.")
                : __('I found your businesses on Google.'))
            ->body($this->channels === []
                ? __('Finish the Google sign-in, then ask me to check again.')
                : __('Which location should I manage?'))
            ->{$this->channels === [] ? 'warning' : 'success'}()
            ->send();
    }

    public function chooseLocation(string $channelId, LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        try {
            $location = $onboardingService->complete($this->onboarding($tenant), auth()->user(), $channelId);
        } catch (ModelNotFoundException) {
            Notification::make()
                ->title(__('This location setup is already complete.'))
                ->success()
                ->send();

            $this->redirect(Dashboard::getUrl([], true, 'dashboard', $tenant));

            return;
        } catch (ValidationException $exception) {
            Notification::make()
                ->title(__("I couldn't connect that Google location."))
                ->body(collect($exception->errors())->flatten()->first() ?: __('Please choose another location.'))
                ->danger()
                ->send();

            return;
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't connect that Google location."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Location added'))
            ->body(__("I've added :location from Google and started managing it.", ['location' => $location->name]))
            ->success()
            ->send();

        $this->redirect(Dashboard::getUrl([], true, 'dashboard', $tenant));
    }

    public function cancel(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        try {
            $onboardingService->cancel($this->onboarding($tenant), auth()->user());
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't cancel the Google setup yet."))
                ->body(__('Please try again in a moment, or keep it for later.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Location setup cancelled'))
            ->success()
            ->send();

        $this->redirect(Dashboard::getUrl([], true, 'dashboard', $tenant));
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
    }

    public function statusLabel(): string
    {
        return LocationOnboardingStatus::tryFrom($this->onboardingStatus)?->label()
            ?? LocationOnboardingStatus::STARTED->label();
    }

    private function onboarding(?Tenant $tenant): LocationOnboarding
    {
        abort_if($tenant === null, 404);

        return app(LocationOnboardingService::class)->findForUser(
            $this->onboardingId,
            auth()->user(),
            $tenant,
        );
    }
}
