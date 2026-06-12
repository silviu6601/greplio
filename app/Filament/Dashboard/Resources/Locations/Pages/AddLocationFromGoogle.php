<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Services\Greplio\LocationOnboardingService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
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
        return __('Connect Google Business Profile');
    }

    public function getHeading(): string|Htmlable
    {
        return __('Connect Google Business Profile');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            LocationResource::getUrl('index') => __('Business Profiles'),
            self::getUrl() => __('Setup Greplio'),
            __('Connect Google Business Profile'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('locations')
                ->label(__('Locations'))
                ->color('gray')
                ->url(LocationResource::getUrl('index')),
        ];
    }

    public function save(LocationOnboardingService $locationOnboardingService): void
    {
        $this->resetErrorBag();

        if (blank($this->place_id)) {
            $this->addError('place_id', __('Choose a Google suggestion so Greplio can save the real Place ID.'));
            $this->warn(__('Google location not saved'), __('Choose a Google suggestion so Greplio can save the real Place ID.'));

            return;
        }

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
                collect($exception->errors())->flatten()->first() ?: __('Choose a Google suggestion so Greplio can save the real Place ID.'),
            );

            return;
        } catch (AuthorizationException) {
            $this->warn(__('Google location not saved'), __('This location does not belong to the current workspace.'));

            return;
        }

        Notification::make()
            ->success()
            ->title(__('Google location saved'))
            ->body($location->name)
            ->send();
    }

    public function googleMapsBrowserKey(): string
    {
        return (string) config('services.google.maps_browser_key');
    }

    public function debugGooglePlaces(): bool
    {
        return (bool) config('app.debug');
    }

    public static function canAccess(array $parameters = []): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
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
}
