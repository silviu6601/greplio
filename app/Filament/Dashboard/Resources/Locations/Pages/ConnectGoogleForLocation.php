<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\ReviewReplyAutomationMode;
use App\Constants\TenancyPermissionConstants;
use App\Exceptions\GreplioDemoWriteBlockedException;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\Location;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\User;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\BundleSocialPortalService;
use App\Services\Greplio\BundleSocial\GoogleBusinessBindingIntegrityService;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\LocationConnectionHealthService;
use App\Services\Greplio\LocationProviderActionService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Cache;

class ConnectGoogleForLocation extends ViewRecord
{
    protected static string $resource = LocationResource::class;

    protected string $view = 'filament.dashboard.resources.locations.pages.connect-google-for-location';

    public string $reviewReplyMode = ReviewReplyAutomationMode::MANUAL_ONLY;

    public ?int $pendingDestinationId = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (request()->boolean('bundle_social_return')) {
            $this->reconcileAfterReturn();
        }

        $this->reviewReplyMode = $this->location()->monitoringSetting?->review_reply_mode
            ?? ReviewReplyAutomationMode::MANUAL_ONLY;
    }

    public function getTitle(): string
    {
        return __('Connect Google Business');
    }

    public function getSubheading(): string
    {
        return __('Connect the Google account that manages this exact Business Profile. Each Greplio location must be connected separately.');
    }

    public function connectGoogle(BundleSocialPortalService $service): mixed
    {
        $this->authorizeAccess();
        $location = $this->location();

        try {
            $url = $service->createForLocation(
                $location,
                LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: Filament::getTenant()).'?bundle_social_return=1',
            );
        } catch (BundleSocialClientException $exception) {
            report($exception);

            Notification::make()
                ->title(__("We couldn't start the Google connection. Please try again."))
                ->warning()
                ->send();

            return null;
        }

        Notification::make()
            ->title(__('Opening Google connection.'))
            ->success()
            ->send();

        return redirect($url);
    }

    public function refreshGoogle(): mixed
    {
        $this->authorizeAccess();
        $location = $this->location();
        $connection = app(BundleGoogleBusinessConnectionService::class)->reconcile($location);

        if ($connection['connected']) {
            Notification::make()
                ->title(__('Google Business connection verified.'))
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title(__('Google Business is not fully connected yet.'))
                ->body((string) ($connection['reason'] ?? __('Please connect Google Business through Bundle.social.')))
                ->warning()
                ->send();
        }

        return redirect(request()->header('Referer')
            ?? LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: Filament::getTenant()));
    }

    public function doLater(): mixed
    {
        $location = $this->location();

        return redirect(LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: Filament::getTenant()));
    }

    public function updatedReviewReplyMode(string $value): void
    {
        $this->saveReviewReplyMode($value);
    }

    public function saveReviewReplyMode(?string $value = null): void
    {
        $this->authorizeAccess();
        $mode = $value ?? $this->reviewReplyMode;

        if (! in_array($mode, [
            ReviewReplyAutomationMode::MANUAL_ONLY,
            ReviewReplyAutomationMode::AUTO_SAFE_ONLY,
            ReviewReplyAutomationMode::APPROVAL_REQUIRED,
        ], true)) {
            return;
        }

        $location = $this->location();
        $setting = $location->monitoringSetting()->firstOrCreate(
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
            ],
            [
                'reviews_monitoring_enabled' => true,
                'business_profile_monitoring_enabled' => true,
                'review_reply_mode' => $mode,
            ],
        );

        $setting->update(['review_reply_mode' => $mode]);

        Notification::make()
            ->title(__('Automatic reply setting saved.'))
            ->success()
            ->send();
    }

    public function selectDestination(int $destinationId, SocialConnectionService $service): mixed
    {
        return $this->bindDestination($destinationId, $service);
    }

    public function prepareDestination(int $destinationId): void
    {
        $this->authorizeAccess();

        $destination = SocialDestination::query()
            ->whereKey($destinationId)
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->where('provider', 'GOOGLE_BUSINESS')
            ->first();

        if ($destination === null) {
            Notification::make()
                ->title(__('Business Profile no longer available.'))
                ->warning()
                ->send();

            return;
        }

        $this->pendingDestinationId = $destinationId;
    }

    public function cancelDestinationSelection(): void
    {
        $this->pendingDestinationId = null;
    }

    public function locationName(): string
    {
        return (string) $this->location()->name;
    }

    public function confirmDestination(SocialConnectionService $service): mixed
    {
        $destinationId = $this->pendingDestinationId;
        $this->pendingDestinationId = null;

        if ($destinationId === null) {
            return null;
        }

        return $this->bindDestination($destinationId, $service);
    }

    private function bindDestination(int $destinationId, SocialConnectionService $service): mixed
    {
        $this->authorizeAccess();
        $location = $this->location();

        $destination = SocialDestination::query()
            ->whereKey($destinationId)
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->where('provider', 'GOOGLE_BUSINESS')
            ->firstOrFail();

        try {
            $existing = $destination->locationDestinations()
                ->where('location_id', $location->id)
                ->where('provider', 'GOOGLE_BUSINESS')
                ->where('role', 'primary')
                ->first();

            if ($existing !== null) {
                $service->changeDestination($destination, $location);
            } else {
                $binding = $service->mapDestination($destination, $location);
                $service->verifyBinding($binding);
            }
        } catch (SocialRoutingException $exception) {
            Notification::make()
                ->title(__('Google Business Profile needs attention.'))
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return null;
        }

        Notification::make()
            ->title(__('Business Profile verified.'))
            ->success()
            ->send();

        return redirect(LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: Filament::getTenant()));
    }

    public function health(): array
    {
        return app(LocationConnectionHealthService::class)->forLocation($this->location());
    }

    /**
     * @return array{connected: bool, conflict: bool, reason: ?string, binding_name: ?string}
     */
    public function connection(): array
    {
        $location = $this->location();
        $connection = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);
        $binding = app(GoogleBusinessBindingIntegrityService::class)->latestPrimaryBindingFor($location);
        $bindingName = null;

        if ($binding !== null && $binding->destination !== null) {
            $bindingName = $binding->destination->name;
        }

        return [
            'connected' => (bool) $connection['connected'],
            'conflict' => (bool) ($connection['conflict'] ?? false),
            'reason' => $connection['connected'] ? null : (string) ($connection['reason'] ?? ''),
            'binding_name' => $bindingName,
        ];
    }

    public function providerSetup(): array
    {
        return app(LocationProviderActionService::class)->forLocation($this->location());
    }

    public function destinations(): array
    {
        $location = $this->location();
        $tenant = Filament::getTenant();
        $workspace = SocialWorkspace::query()
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->where('location_id', $location->id)
            ->where('provider_slug', 'bundle_social')
            ->where('role', 'primary')
            ->first();

        if ($workspace === null) {
            return [];
        }

        $connectionId = $workspace->connections()->where('provider', 'GOOGLE_BUSINESS')->value('id');
        $integrity = app(GoogleBusinessBindingIntegrityService::class);
        $currentBinding = $integrity->latestPrimaryBindingFor($location);
        $user = auth()->user();

        return SocialDestination::query()
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->where('social_connection_id', $connectionId)
            ->orderBy('name')
            ->get()
            ->map(function (SocialDestination $destination) use ($location, $tenant, $integrity, $currentBinding, $user): array {
                $channel = (string) $destination->external_channel_id;
                $boundHere = $currentBinding !== null
                    && $currentBinding->provider_channel_id === $channel;
                $otherBinding = $integrity->otherVerifiedBindingsForChannel($channel, $location->id)->first();

                return [
                    'id' => $destination->id,
                    'name' => $destination->name,
                    'address' => $destination->address,
                    'category' => data_get($destination->metadata, 'channel.category')
                        ?? data_get($destination->metadata, 'category'),
                    'bound_here' => $boundHere,
                    'bound_elsewhere_label' => $otherBinding !== null
                        ? $integrity->safeBindingLabelFor($otherBinding, (int) $tenant?->getKey(), $user instanceof User ? $user : null)
                        : null,
                    'disabled' => $otherBinding !== null,
                ];
            })
            ->all();
    }

    private function reconcileAfterReturn(): void
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return;
        }

        $location = $this->location();
        $cacheKey = 'greplio:bundle-social:location-return:'.$location->id;

        if (! Cache::add($cacheKey, true, now()->addMinutes(5))) {
            return;
        }

        app(BundleGoogleBusinessConnectionService::class)->reconcile($location);
    }

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            abort(403);
        }

        if ((bool) $tenant->is_demo) {
            throw new GreplioDemoWriteBlockedException('google connection');
        }

        if (! app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        )) {
            abort(403);
        }
    }

    private function location(): Location
    {
        return Location::query()->findOrFail($this->getRecord()->getKey());
    }
}
