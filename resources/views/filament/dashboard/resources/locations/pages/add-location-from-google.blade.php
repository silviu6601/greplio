<x-filament-panels::page>
    <div class="space-y-6">
        <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="space-y-2">
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Setup Greplio > Connect Google Business Profile') }}</p>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Search your Google Business Profile') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Start typing your public business name, then choose the Google suggestion that matches your location. Greplio uses this to confirm the location and prepare review/profile monitoring.') }}
                </p>
            </div>

            @if (blank($this->googleMapsBrowserKey()))
                <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                    {{ __('Add GOOGLE_MAPS_BROWSER_KEY to enable Google business suggestions.') }}
                </div>
            @else
                <div
                    id="google-places-status"
                    class="mt-4 hidden rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                ></div>
            @endif

            <form wire:submit.prevent="save" class="mt-6 space-y-6">
                <div class="space-y-2">
                    <label for="place-search" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                        {{ __('Google location search') }}
                    </label>
                    <input
                        id="place-search"
                        type="text"
                        autocomplete="off"
                        wire:model.live="google_place_search"
                        placeholder="{{ __('Example: Greplio Dental Bucharest') }}"
                        title="{{ __('Search by the name customers see on Google Maps.') }}"
                        class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                    >
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Choose a Google suggestion. Manual setup is only for cases where Google data is not available yet.') }}
                    </p>
                </div>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="space-y-2">
                        <label for="google_place_id" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Place ID') }}</label>
                        <input id="google_place_id" type="text" wire:model.live="place_id" readonly class="block w-full rounded-lg border-gray-300 bg-gray-50 shadow-sm dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                        @error('place_id')
                            <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <label for="business-name" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Business Name') }}</label>
                        <input id="business-name" type="text" wire:model.live="name" placeholder="{{ __('Filled from Google') }}" title="{{ __('This should match the public name customers recognize.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2 md:col-span-2">
                        <label for="formatted_address" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Formatted Address') }}</label>
                        <input id="formatted_address" type="text" wire:model.live="formatted_address" placeholder="{{ __('Filled from Google') }}" title="{{ __('Confirm the address before saving.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2">
                        <label for="phone" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Phone') }}</label>
                        <input id="phone" type="text" wire:model.live="phone" placeholder="{{ __('Filled from Google when available') }}" title="{{ __('Greplio uses this for profile checks and reports.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2">
                        <label for="website" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Website') }}</label>
                        <input id="website" type="url" wire:model.live="website" placeholder="{{ __('https://yourbusiness.com') }}" title="{{ __('Confirm the website customers should see.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2 md:col-span-2">
                        <label for="google_maps_url" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Google Maps URL') }}</label>
                        <input id="google_maps_url" type="url" wire:model.live="google_maps_url" placeholder="{{ __('Filled from Google') }}" title="{{ __('Greplio uses this listing link to help resolve review/profile data.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2">
                        <label for="lat" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Latitude') }}</label>
                        <input id="lat" type="number" step="any" wire:model.live="latitude" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2">
                        <label for="lng" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Longitude') }}</label>
                        <input id="lng" type="number" step="any" wire:model.live="longitude" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>
                </div>

                <textarea id="address_components_json" wire:model.live="address_components_json" class="hidden"></textarea>
                <textarea id="raw_place_payload_json" wire:model.live="raw_place_payload_json" class="hidden"></textarea>

                <label class="flex items-center gap-3 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" wire:model.live="update_existing" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950">
                    <span>{{ __('Update an existing location if this Google profile is already in Greplio') }}</span>
                </label>

                <div class="flex items-center justify-end gap-3">
                    <a href="{{ \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('index') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white">
                        {{ __('Cancel') }}
                    </a>
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        class="inline-flex items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:opacity-70 dark:focus:ring-offset-gray-900"
                    >
                        {{ __('Save Google Business Profile') }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    @if (filled($this->googleMapsBrowserKey()))
        <script>
            (() => {
                const apiKey = @js($this->googleMapsBrowserKey());
                const debug = @js($this->debugGooglePlaces());
                const scriptId = 'greplio-google-places-script';
                const callbackName = 'greplioInitGooglePlacesAutocompletePage';
                const autocompleteFlag = 'greplioAutocompleteReady';

                const log = (...args) => {
                    if (debug) {
                        console.info('[Greplio Places]', ...args);
                    }
                };

                const status = (message) => {
                    const element = document.getElementById('google-places-status');

                    if (!element) {
                        return;
                    }

                    element.textContent = message;
                    element.classList.remove('hidden');
                };

                const setFieldValue = (id, value) => {
                    const field = document.getElementById(id);

                    if (!field) {
                        return;
                    }

                    field.value = value ?? '';
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                    field.dispatchEvent(new Event('change', { bubbles: true }));
                };

                const initAutocomplete = () => {
                    const searchInput = document.getElementById('place-search');

                    if (!searchInput) {
                        log('Search input not ready yet.');
                        return;
                    }

                    if (searchInput.dataset[autocompleteFlag] === '1') {
                        return;
                    }

                    if (!window.google?.maps?.places?.Autocomplete) {
                        status(@js(__('Google Places is unavailable. Check that the browser key allows Maps JavaScript API and Places API.')));
                        log('Places library unavailable.');
                        return;
                    }

                    searchInput.dataset[autocompleteFlag] = '1';

                    const autocomplete = new window.google.maps.places.Autocomplete(searchInput, {
                        fields: [
                            'address_components',
                            'formatted_address',
                            'formatted_phone_number',
                            'geometry',
                            'international_phone_number',
                            'name',
                            'place_id',
                            'url',
                            'website',
                        ],
                        types: ['establishment'],
                    });

                    autocomplete.addListener('place_changed', () => {
                        const place = autocomplete.getPlace();
                        const latitude = place.geometry?.location?.lat?.();
                        const longitude = place.geometry?.location?.lng?.();
                        const safePayload = {
                            place_id: place.place_id ?? null,
                            name: place.name ?? null,
                            formatted_address: place.formatted_address ?? null,
                            formatted_phone_number: place.formatted_phone_number ?? place.international_phone_number ?? null,
                            website: place.website ?? null,
                            geometry: {
                                location: {
                                    lat: latitude ?? null,
                                    lng: longitude ?? null,
                                },
                            },
                            url: place.url ?? null,
                            address_components: place.address_components ?? [],
                            source: 'google_places_autocomplete',
                        };

                        setFieldValue('google_place_id', safePayload.place_id);
                        setFieldValue('business-name', safePayload.name);
                        setFieldValue('formatted_address', safePayload.formatted_address);
                        setFieldValue('phone', safePayload.formatted_phone_number);
                        setFieldValue('website', safePayload.website);
                        setFieldValue('google_maps_url', safePayload.url);
                        setFieldValue('lat', latitude);
                        setFieldValue('lng', longitude);
                        setFieldValue('address_components_json', JSON.stringify(place.address_components ?? []));
                        setFieldValue('raw_place_payload_json', JSON.stringify(safePayload));
                    });

                    log('Autocomplete initialized.');
                };

                window[callbackName] = () => {
                    log('Google script loaded.');
                    initAutocomplete();
                };

                if (window.google?.maps?.places?.Autocomplete) {
                    initAutocomplete();
                    return;
                }

                if (!document.getElementById(scriptId)) {
                    const script = document.createElement('script');
                    script.id = scriptId;
                    script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&libraries=places&callback=${callbackName}`;
                    script.async = true;
                    script.defer = true;
                    script.onerror = () => status(@js(__('Google Maps JavaScript could not be loaded. Check the browser key and allowed referrers.')));
                    document.head.appendChild(script);
                    log('Google script requested.');
                }

                document.addEventListener('livewire:navigated', initAutocomplete);
            })();
        </script>
    @endif
</x-filament-panels::page>
