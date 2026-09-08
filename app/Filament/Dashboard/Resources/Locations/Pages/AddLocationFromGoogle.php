<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\DataForSeoConnectionCheckService;
use App\Services\Greplio\LocationOnboardingService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

class AddLocationFromGoogle extends Page
{
    protected static string $resource = LocationResource::class;

    protected string $view = 'filament.dashboard.resources.locations.pages.add-location-from-google';

    public ?string $google_place_search = null;

    public ?string $place_id = null;

    public ?string $name = null;

    public ?string $formatted_address = null;

    public ?string $phone = null;

    public ?string $website = null;

    public ?float $latitude = null;

    public ?float $longitude = null;

    public ?string $google_maps_url = null;

    public ?string $address_components_json = null;

    public ?string $raw_place_payload_json = null;

    public bool $update_existing = false;

    public function getTitle(): string|Htmlable
    {
        return __('Add Location');
    }

    public function getHeading(): string|Htmlable
    {
        return __('Add Location');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Add a business location for Greplio to monitor.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            LocationResource::getUrl('index') => __('Locations'),
            __('Add Location'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            GreplioActionStyle::tertiary(
                Action::make('locations')
                    ->label(__('Locations'))
                    ->url(LocationResource::getUrl('index'))
            ),
            ActionGroup::make([
                GreplioActionStyle::secondary(
                    Action::make('addManually')
                        ->label(__('Add manually'))
                        ->tooltip(__('Use manual setup only when the location cannot be found from Google yet.'))
                        ->url(LocationResource::getUrl('create'))
                ),
                GreplioActionStyle::secondary(
                    Action::make('checkDataForSeoConnection')
                        ->label(__('Check DataForSEO connection'))
                        ->icon('heroicon-o-signal')
                        ->tooltip(__('Checks provider readiness. Hidden from normal tenant users.'))
                        ->visible(fn (): bool => self::canUseDebugActions())
                        ->action(function (DataForSeoConnectionCheckService $connectionCheckService): void {
                            $result = $connectionCheckService->check();
                            $notification = Notification::make();

                            ($result['ok'] ? $notification->success() : $notification->warning())
                                ->title($result['title'])
                                ->body($result['message'])
                                ->send();
                        })
                ),
            ])
                ->label(__('More actions'))
                ->icon('heroicon-o-ellipsis-vertical')
                ->iconButton(),
        ];
    }

    public function save(LocationOnboardingService $locationOnboardingService): mixed
    {
        $location = $this->persistLocation($locationOnboardingService);

        if ($location === null) {
            return null;
        }

        return redirect()->to(LocationResource::getUrl('connect-google', [
            'record' => $location,
        ], true, 'dashboard', tenant: Filament::getTenant()));
    }

    public function saveAndAddAnother(LocationOnboardingService $locationOnboardingService): void
    {
        if ($this->persistLocation($locationOnboardingService) !== null) {
            $this->resetGoogleForm();
        }
    }

    private function persistLocation(LocationOnboardingService $locationOnboardingService): ?Location
    {
        $this->resetErrorBag();

        if (blank($this->place_id)) {
            $this->addError('place_id', __('Choose a Google result from the list before saving, or use Add manually.'));
            $this->warn(__('Google location not saved'), __('Choose a Google result from the list before saving, or use Add manually.'));

            return null;
        }

        $wasExisting = $this->hasExistingGoogleIdentity();

        try {
            $location = $locationOnboardingService->createOrUpdateFromGooglePlace(
                Filament::getTenant(),
                $this->placePayload(),
                updateExisting: $this->update_existing,
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            $this->warn(
                __('Google location not saved'),
                collect($exception->errors())->flatten()->first() ?: __('Choose a Google result from the list before saving, or use Add manually.'),
            );

            return null;
        } catch (AuthorizationException) {
            $this->warn(__('Google location not saved'), __('This location does not belong to the current workspace.'));

            return null;
        }

        BootstrapLocationMonitoringJob::dispatch($location->tenant_id, $location->id);

        Notification::make()
            ->success()
            ->title($wasExisting ? __('Location updated from Google profile data.') : __('Location saved.'))
            ->body($this->providerReady()
                ? __('Greplio is starting review monitoring, Google profile data import, and SEO suggestions.')
                : __('Monitoring will start once Google search is available.'))
            ->send();

        return $location;
    }

    public function googleMapsBrowserKey(): string
    {
        return (string) config('services.google.maps_browser_key');
    }

    public function debugGooglePlaces(): bool
    {
        return (bool) config('app.debug');
    }

    public function canSeeGoogleAdminNote(): bool
    {
        return self::canUseDebugActions();
    }

    public static function canAccess(array $parameters = []): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null || (bool) Filament::getTenant()->is_demo) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function placePayload(): array
    {
        $rawPlacePayload = $this->jsonArray($this->raw_place_payload_json);
        $addressComponents = $this->jsonArray($this->address_components_json);
        $placePayload = array_merge($rawPlacePayload, [
            'place_id' => $this->place_id,
            'name' => $this->name,
            'formatted_address' => $this->formatted_address,
            'formatted_phone_number' => $this->phone,
            'website' => $this->website,
            'geometry' => [
                'location' => [
                    'lat' => $this->latitude,
                    'lng' => $this->longitude,
                ],
            ],
            'url' => $this->google_maps_url,
            'source' => $rawPlacePayload['source'] ?? 'google_places_autocomplete',
        ]);

        if ($addressComponents !== []) {
            $placePayload['address_components'] = $addressComponents;
        }

        return $placePayload;
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonArray(?string $value): array
    {
        if (blank($value)) {
            return [];
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function warn(string $title, string $message): void
    {
        Notification::make()
            ->warning()
            ->title($title)
            ->body($message)
            ->send();
    }

    private function hasExistingGoogleIdentity(): bool
    {
        return filled($this->place_id)
            && ExternalLocationIdentity::query()
                ->where('tenant_id', Filament::getTenant()?->getKey())
                ->where('provider_slug', 'google')
                ->where('external_id_type', 'place_id')
                ->where('external_id_value', $this->place_id)
                ->exists();
    }

    private static function canUseDebugActions(): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            || filter_var(config('services.dataforseo.debug', false), FILTER_VALIDATE_BOOL);
    }

    private function providerReady(): bool
    {
        return filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password'));
    }

    private function resetGoogleForm(): void
    {
        $this->google_place_search = null;
        $this->place_id = null;
        $this->name = null;
        $this->formatted_address = null;
        $this->phone = null;
        $this->website = null;
        $this->latitude = null;
        $this->longitude = null;
        $this->google_maps_url = null;
        $this->address_components_json = null;
        $this->raw_place_payload_json = null;
        $this->update_existing = false;
    }
}
