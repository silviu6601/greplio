<?php

namespace App\Filament\Dashboard\Pages\Onboarding;

use App\Constants\GoogleConnectionStatus;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;

class ConnectGoogleBusiness extends Page
{
    protected string $view = 'filament.dashboard.pages.onboarding.connect-google-business';

    protected static ?string $slug = 'onboarding/google/{location}';

    public int $locationId = 0;

    /** @var array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}> */
    public array $channels = [];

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
        $this->location();

        $channels = session('google_business_channels', []);
        $this->channels = is_array($channels)
            ? array_values(array_filter($channels, 'is_array'))
            : [];

        $error = session('google_business_error');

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
        return __('Connect Google Business Profile');
    }

    public function getSubheading(): ?string
    {
        return __("I'll connect to your Google Business Profile and find the location you want me to manage.");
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
            Notification::make()
                ->title(__("I can't connect to Google yet."))
                ->body(__('Please ask your Greplio administrator to finish the Google connection setup.'))
                ->warning()
                ->send();

            return;
        }

        try {
            $url = $service->connectUrl($location, route('onboarding.google.callback', [
                'tenant' => Filament::getTenant()->uuid,
                'location' => $location->getKey(),
            ]));
        } catch (BundleSocialException) {
            $service->markError($location);

            Notification::make()
                ->title(__("I couldn't start the Google connection."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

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
            Notification::make()
                ->title(__("I can't connect to Google yet."))
                ->body(__('Please ask your Greplio administrator to finish the Google connection setup.'))
                ->warning()
                ->send();

            return;
        }

        try {
            $this->channels = $service->channels($location);
        } catch (BundleSocialException) {
            $service->markError($location);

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

    public function chooseLocation(string $channelId): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);

        try {
            $channel = app(GoogleBusinessConnectionService::class)->connectLocation($location, $channelId);
        } catch (ValidationException $exception) {
            app(GoogleBusinessConnectionService::class)->markError($location);

            Notification::make()
                ->title(__("I couldn't connect that Google location."))
                ->body(collect($exception->errors())->flatten()->first() ?: __('Please choose another location.'))
                ->danger()
                ->send();

            return;
        } catch (BundleSocialException) {
            Notification::make()
                ->title(__("I couldn't connect that location."))
                ->body(__('Please try again in a moment.'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('Connected'))
            ->body(__("I've connected :location. I'll start getting to know this location.", ['location' => $channel['name']]))
            ->success()
            ->send();

        $this->redirect(Dashboard::getUrl([], true, 'dashboard', Filament::getTenant()));
    }

    public function disconnect(): void
    {
        $location = $this->location();
        $this->authorizeManagement($location);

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

        $this->channels = [];

        Notification::make()
            ->title(__('Google disconnected'))
            ->body(__('The location is still in Greplio. You can reconnect it whenever you are ready.'))
            ->success()
            ->send();
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
    }

    public function statusLabel(Location $location): string
    {
        return match ($location->googleStatus()) {
            GoogleConnectionStatus::CONNECTED => __('Connected'),
            GoogleConnectionStatus::CONNECTING => __('Ready to finish'),
            GoogleConnectionStatus::ERROR => __('Connection needs attention'),
            default => __('Not connected yet'),
        };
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
}
