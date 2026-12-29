<?php

namespace App\Filament\Dashboard\Pages\Onboarding;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Location\Overview;
use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;

class ConnectGoogleBusiness extends Page
{
    protected string $view = 'filament.dashboard.pages.onboarding.connect-google-business';

    protected static string $layout = 'filament.dashboard.layouts.focused';

    protected static ?string $slug = 'onboarding/google/{location}';

    public int $locationId = 0;

    /** @var array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}> */
    public array $channels = [];

    public bool $providerConfigured = false;

    public bool $authorizationStarted = false;

    public string $selectedChannelId = '';

    public string $channelSearch = '';

    public ?string $inlineError = null;

    public ?string $inlineNotice = null;

    /** @var array<int, string> */
    public array $connectedChannelIds = [];

    public static function shouldRegisterNavigation(): bool
    {
        return false;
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
            ->action(function (): void {
                $this->disconnect();
            });
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $location = $this->location();
        $this->providerConfigured = app(GoogleBusinessConnectionService::class)->isConfigured();
        $this->authorizationStarted = filled($location->bundle_team_id);
        $this->connectedChannelIds = $location->tenant->locations()
            ->whereNotNull('google_location_id')
            ->whereKeyNot($location->getKey())
            ->pluck('google_location_id')
            ->map(static fn ($id): string => (string) $id)
            ->values()
            ->all();

        $channels = session('google_business_channels', []);
        $this->channels = is_array($channels)
            ? array_values(array_filter($channels, 'is_array'))
            : [];

        $error = session('google_business_error');

        if (is_string($error) && $error !== '') {
            $this->inlineError = $error;
        } elseif (session()->has('google_business_channels') && $this->channels === [] && ! $location->isGoogleConnected()) {
            $this->inlineError = __("I connected to Google, but I couldn't find any businesses this account can manage. Try a different Google account or check again.");
        }

        $this->syncSingleEligibleSelection();
    }

    public function getTitle(): string
    {
        return __('Connect Google Business Profile');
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
        return ! $this->location()->isGoogleConnected() && $this->channels !== [];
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

    public function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->findOrFail($this->locationId);

        abort_unless(
            app(LocationAccessService::class)->canAccess(auth()->user(), $location),
            403,
        );

        return $location;
    }

    public function connect(): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);
        $service = app(GoogleBusinessConnectionService::class);

        if (! $service->isConfigured()) {
            $this->inlineError = __('I can\'t connect to Google yet. Please ask your Greplio administrator to finish the Google connection setup.');

            return;
        }

        try {
            $this->inlineError = null;
            $tenant = Filament::getTenant();
            abort_if($tenant === null, 404);
            $url = $service->connectUrl(
                $location,
                $service->callbackUrl($location, $tenant),
            );
            $this->authorizationStarted = true;
        } catch (BundleSocialException) {
            $service->markError($location);
            $this->inlineError = __("I couldn't start the Google connection. Please try again in a moment.");

            return;
        }

        $this->redirect($url);
    }

    public function checkConnection(): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);
        $service = app(GoogleBusinessConnectionService::class);

        if (! $service->isConfigured()) {
            $this->inlineError = __('I can\'t connect to Google yet. Please ask your Greplio administrator to finish the Google connection setup.');

            return;
        }

        try {
            $selection = $service->locationChannelSelection($location);
            $this->channels = $selection['channels'];
            $this->authorizationStarted = filled($location->bundle_team_id);

            if ($selection['selected_channel'] !== null) {
                $service->assignChannel($location, $selection['selected_channel']);

                session()->flash('location_connection_success', [
                    'name' => $location->google_location_name ?: $location->name,
                ]);

                $this->redirect($this->homeUrl());

                return;
            }
        } catch (ValidationException $exception) {
            $service->markError($location);
            $this->inlineError = collect($exception->errors())->flatten()->first()
                ?: __("I couldn't verify that Google business for this location.");

            return;
        } catch (BundleSocialException) {
            $service->markError($location);
            $this->inlineError = __("I couldn't reach Google just now. Please try again in a moment.");

            return;
        }

        if ($this->channels === []) {
            $this->inlineError = __("I couldn't find any Google businesses this account can manage. Try a different Google account or check again.");
            $this->inlineNotice = null;

            return;
        }

        $this->inlineError = null;
        $this->inlineNotice = __('I found the businesses this Google account can manage.');
    }

    public function useDifferentGoogleAccount(): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);

        try {
            app(GoogleBusinessConnectionService::class)->disconnect($location);
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't reset the Google connection. Please try again in a moment.");

            return;
        }

        $this->channels = [];
        $this->selectedChannelId = '';
        $this->authorizationStarted = filled($location->refresh()->bundle_team_id);
        $this->connect();
    }

    public function addSelectedLocation(): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);

        $this->resetValidation('selectedChannelId');
        $this->inlineError = null;
        $this->inlineNotice = null;
        $this->syncSingleEligibleSelection();

        if (blank($this->selectedChannelId)) {
            $this->addError('selectedChannelId', __('Choose the business you want me to manage.'));

            return;
        }

        try {
            app(GoogleBusinessConnectionService::class)->connectLocation($location, $this->selectedChannelId);
        } catch (ValidationException $exception) {
            app(GoogleBusinessConnectionService::class)->markError($location);
            $message = collect($exception->errors())->flatten()->first() ?: __('Please choose another location.');
            $this->inlineError = $message;
            $this->addError('selectedChannelId', $message);

            return;
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't connect that location. Please try again in a moment.");

            return;
        }

        session()->flash('location_connection_success', [
            'name' => $location->google_location_name ?: $location->name,
        ]);

        $this->redirect($this->homeUrl());
    }

    public function connectChannel(string $channelId): void
    {
        $this->channelSearch = '';
        $this->selectedChannelId = $channelId;
        $this->addSelectedLocation();
    }

    private function homeUrl(): string
    {
        return Overview::getUrl(['location' => $this->locationId], true, 'dashboard', Filament::getTenant());
    }

    public function disconnect(): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);

        try {
            app(GoogleBusinessConnectionService::class)->disconnect($location);
        } catch (BundleSocialException) {
            $this->inlineError = __("I couldn't disconnect Google yet. Please try again in a moment. The location has not been changed.");

            return;
        }

        $this->channels = [];
        $this->selectedChannelId = '';
        $this->inlineError = null;
        $this->inlineNotice = __('Google is disconnected. The location is still in Greplio, and you can reconnect whenever you are ready.');
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
    }

    public function canManageCurrentLocation(): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $this->location());
    }

    private function authorizeManagement(Location $location): void
    {
        abort_unless(
            app(LocationAccessService::class)->canManage(auth()->user(), $location),
            403,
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
