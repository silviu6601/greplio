<?php

namespace App\Filament\Dashboard\Pages\Onboarding;

use App\Constants\LocationOnboardingStatus;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Location\Overview;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationOnboardingService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class AddLocation extends Page
{
    protected string $view = 'filament.dashboard.pages.onboarding.add-location';

    protected static string $layout = 'filament.dashboard.layouts.focused';

    protected static ?string $slug = 'onboarding/location';

    public int $onboardingId = 0;

    /** @var array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}> */
    public array $channels = [];

    public bool $providerConfigured = false;

    public string $selectedChannelId = '';

    public string $channelSearch = '';

    public ?string $inlineError = null;

    public bool $noBusinesses = false;

    /** @var array<int, string> */
    public array $connectedChannelIds = [];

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
        $this->providerConfigured = app(GoogleBusinessConnectionService::class)->isConfigured();

        $channels = session("google_business_onboarding_{$this->onboardingId}_channels", []);
        $this->channels = is_array($channels)
            ? array_values(array_filter($channels, 'is_array'))
            : [];

        $error = session("google_business_onboarding_{$this->onboardingId}_error");

        if (is_string($error) && $error !== '') {
            $this->inlineError = $error;
        }
        $this->noBusinesses = session()->has("google_business_onboarding_{$this->onboardingId}_channels") && $this->channels === [];

        if ($this->channels === [] && filled($onboarding->bundle_team_id) && $onboarding->statusEnum() === LocationOnboardingStatus::READY) {
            try {
                $selection = $onboardingService->channelSelection($onboarding, auth()->user());
                $this->channels = $selection['channels'];
                $this->noBusinesses = $this->channels === [];
            } catch (BundleSocialException) {
                $this->inlineError = __("I couldn't reload your Google businesses. Please try again in a moment.");
            }
        }

        $this->markConnectedChannels();
        $this->syncSingleEligibleSelection();

        if ($this->inlineError === null) {
            // One possible business needs no question; "Add business" goes straight to Google.
            if ($this->singleEligibleChannel() !== null) {
                $this->addSelectedLocation($onboardingService);
            } elseif (request()->boolean('start') && $this->channels === [] && ! $this->noBusinesses) {
                $this->connect($onboardingService);
            }
        }
    }

    public function connectChannel(string $channelId, LocationOnboardingService $onboardingService): void
    {
        $this->channelSearch = '';
        $this->selectedChannelId = $channelId;
        $this->addSelectedLocation($onboardingService);
    }

    public function refreshBusinesses(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $this->inlineError = null;

        try {
            $this->channels = $onboardingService->channelSelection($this->onboarding($tenant), auth()->user())['channels'];
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't reload your Google businesses. Please try again in a moment.");

            return;
        }
        $this->noBusinesses = $this->channels === [];
        $this->markConnectedChannels();
        $this->syncSingleEligibleSelection();
    }

    private function markConnectedChannels(): void
    {
        // A business connected to any workspace cannot be connected again.
        $this->connectedChannelIds = Location::query()->whereIn('google_location_id', array_column($this->channels, 'id'))
            ->pluck('google_location_id')->map(static fn ($id): string => (string) $id)->values()->all();
    }

    public function getTitle(): string
    {
        return __('Add a location');
    }

    public function getHeading(): ?string
    {
        return null;
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function isSelectionStep(): bool
    {
        return $this->channels !== [];
    }

    public function hasSelectableChannels(): bool
    {
        return $this->selectableChannels() !== [];
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function selectableChannels(): array
    {
        return array_values(array_filter(
            $this->filteredChannels(),
            fn (array $channel): bool => ! $this->isChannelAlreadyConnected($channel['id']),
        ));
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}|null
     */
    public function singleEligibleChannel(): ?array
    {
        $channels = $this->selectableChannels();

        return count($channels) === 1 ? $channels[0] : null;
    }

    public function usesLongChannelList(): bool
    {
        return count($this->channels) > 8;
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function filteredChannels(): array
    {
        $search = mb_strtolower(trim($this->channelSearch));

        if ($search === '') {
            return $this->channels;
        }

        return array_values(array_filter(
            $this->channels,
            static fn (array $channel): bool => str_contains(
                mb_strtolower($channel['name'].' '.($channel['address'] ?? '')),
                $search,
            ),
        ));
    }

    public function updatedChannelSearch(): void
    {
        if (blank($this->selectedChannelId)) {
            return;
        }

        $selectionIsVisible = collect($this->filteredChannels())
            ->contains(fn (array $channel): bool => $channel['id'] === $this->selectedChannelId);

        if (! $selectionIsVisible) {
            $this->selectedChannelId = '';
        }

        $this->syncSingleEligibleSelection();
    }

    public function updatedChannels(): void
    {
        if (
            filled($this->selectedChannelId)
            && ! collect($this->channels)->contains(
                fn (array $channel): bool => $channel['id'] === $this->selectedChannelId,
            )
        ) {
            $this->selectedChannelId = '';
        }

        $this->syncSingleEligibleSelection();
    }

    public function isChannelAlreadyConnected(string $channelId): bool
    {
        return in_array($channelId, $this->connectedChannelIds, true);
    }

    public function connect(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $onboarding = $this->onboarding($tenant);
        $service = app(GoogleBusinessConnectionService::class);

        if (! $service->isConfigured()) {
            $this->inlineError = __('I can\'t connect to Google yet. Please ask your Greplio administrator to finish the Google connection setup.');

            return;
        }

        try {
            $this->inlineError = null;
            $callbackUrl = $service->callbackUrl($onboarding, $tenant);
            $url = $onboardingService->connectUrl(
                $onboarding,
                auth()->user(),
                $callbackUrl,
            );
        } catch (BundleSocialException) {
            $service->markOnboardingError($onboarding);
            $this->inlineError = __("I couldn't start the Google connection. Please try again in a moment.");

            return;
        }

        $this->redirect($url);
    }

    public function useDifferentGoogleAccount(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        try {
            $onboardingService->restartProviderConnection($this->onboarding($tenant), auth()->user());
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't reset the Google connection. Please try again in a moment.");

            return;
        }

        $this->channels = [];
        $this->selectedChannelId = '';
        $this->noBusinesses = false;
        $this->connect($onboardingService);
    }

    public function addSelectedLocation(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $this->resetValidation('selectedChannelId');
        $this->inlineError = null;
        $this->syncSingleEligibleSelection();

        if (blank($this->selectedChannelId)) {
            $this->addError('selectedChannelId', __('Choose the business you want me to manage.'));

            return;
        }

        try {
            $location = $onboardingService->complete(
                $this->onboarding($tenant),
                auth()->user(),
                $this->selectedChannelId,
            );
        } catch (ModelNotFoundException) {
            $this->redirect(Dashboard::getUrl([], true, 'dashboard', $tenant));

            return;
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first() ?: __('Please choose another location.');
            $this->inlineError = $message;
            $this->addError('selectedChannelId', $message);

            return;
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't connect that Google location. Please try again in a moment.");

            return;
        }

        session()->flash('location_connection_success', [
            'name' => $location->google_location_name ?: $location->name,
        ]);

        $this->redirect(Overview::getUrl(['location' => $location->getKey()], true, 'dashboard', $tenant));
    }

    public function cancel(LocationOnboardingService $onboardingService): void
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        try {
            $onboardingService->cancel($this->onboarding($tenant), auth()->user());
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't cancel the Google setup yet. Please try again in a moment, or finish later.");

            return;
        }

        $this->redirect(Dashboard::getUrl([], true, 'dashboard', $tenant));
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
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

    private function syncSingleEligibleSelection(): void
    {
        if ($this->channels === []) {
            return;
        }

        $channel = $this->singleEligibleChannel();

        if ($channel !== null) {
            $this->selectedChannelId = $channel['id'];

            return;
        }

        if (
            filled($this->selectedChannelId)
            && ! collect($this->selectableChannels())->contains('id', $this->selectedChannelId)
        ) {
            $this->selectedChannelId = '';
        }
    }
}
