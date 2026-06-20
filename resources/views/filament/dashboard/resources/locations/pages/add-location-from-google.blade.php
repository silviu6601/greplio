<x-filament-panels::page>
    <div class="space-y-6">
        <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="space-y-2">
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Setup Greplio > Add location from Google') }}</p>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Find your location on Google') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Search for the business location you want Greplio to monitor. Choose the matching Google result, confirm the details, and save the location. Greplio will then start review monitoring, Google profile data import, and SEO suggestions automatically.') }}
                </p>
            </div>

            @if (blank($this->googleMapsBrowserKey()))
                <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                    <p>{{ __('Google location search is not available right now. You can try again, or add the location manually from More actions.') }}</p>
                    @if ($this->canSeeGoogleAdminNote())
                        <p class="mt-2 font-medium">{{ __('Admin note: check Maps JavaScript API and Places API browser key.') }}</p>
                    @endif
                </div>
            @else
                <div
                    id="google-places-status"
                    class="mt-4 hidden rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                ></div>
            @endif

            <form wire:submit.prevent="save" class="mt-6 space-y-6">
                <section class="space-y-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('1. Find your location on Google') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Use the business name customers see on Google, for example: Greplio Dental Bucharest.') }}</p>
                    </div>
                    <div class="space-y-2">
                        <label for="place-search" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                            {{ __('Search Google for your location') }}
                        </label>
                        <input
                            id="place-search"
                            type="text"
                            autocomplete="off"
                            wire:model.live="google_place_search"
                            placeholder="{{ __('Start typing your business name or address') }}"
                            title="{{ __('Greplio uses this Google result to confirm the location and prepare review/profile monitoring.') }}"
                            class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                        >
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Choose the Google result that matches this location. Manual setup is only for cases where Google data is not available yet.') }}
                        </p>
                        @error('place_id')
                            <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>
                </section>

                <section class="space-y-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('2. Confirm the details') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('After you choose a Google result, Greplio fills these fields so you can confirm they are correct. You can edit missing details after saving.') }}</p>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="space-y-2">
                        <label for="business-name" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Business Name') }}</label>
                        <input id="business-name" type="text" wire:model.live="name" placeholder="{{ __('Filled from Google after you choose a result') }}" title="{{ __('This should match the public name customers recognize.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                    </div>

                    <div class="space-y-2 md:col-span-2">
                        <label for="formatted_address" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Address') }}</label>
                        <input id="formatted_address" type="text" wire:model.live="formatted_address" placeholder="{{ __('Filled from Google after you choose a result') }}" title="{{ __('Confirm the address before saving.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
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
                        <input id="google_maps_url" type="url" wire:model.live="google_maps_url" placeholder="{{ __('Filled from Google when available') }}" title="{{ __('This is the listing link Greplio uses for profile matching and review monitoring.') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                        <p class="text-sm text-gray-500 dark:text-gray-400" title="{{ __('This is the link customers use to leave honest feedback.') }}">{{ __('Review link uses the public Google listing when a separate review link is not available yet.') }}</p>
                    </div>
                    </div>

                    <details class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                        <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Advanced details') }}</summary>
                        <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-3">
                            <div class="space-y-2">
                                <label for="google_place_id" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Place ID') }}</label>
                                <input id="google_place_id" type="text" wire:model.live="place_id" readonly placeholder="{{ __('Filled from Google') }}" class="block w-full rounded-lg border-gray-300 bg-gray-50 shadow-sm dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                            </div>
                            <div class="space-y-2">
                                <label for="lat" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Latitude') }}</label>
                                <input id="lat" type="number" step="any" wire:model.live="latitude" placeholder="{{ __('Filled from Google') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                            </div>
                            <div class="space-y-2">
                                <label for="lng" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Longitude') }}</label>
                                <input id="lng" type="number" step="any" wire:model.live="longitude" placeholder="{{ __('Filled from Google') }}" class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                            </div>
                        </div>
                    </details>
                </section>

                <textarea id="address_components_json" wire:model.live="address_components_json" class="hidden"></textarea>
                <textarea id="raw_place_payload_json" wire:model.live="raw_place_payload_json" class="hidden"></textarea>

                <label class="flex items-center gap-3 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" wire:model.live="update_existing" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950">
                    <span>{{ __('Update an existing location if this Google result is already in Greplio') }}</span>
                </label>

                <section class="rounded-md border border-gray-200 p-4 dark:border-gray-800">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('3. Save location and start monitoring') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Saving creates or updates the location in Greplio, starts monitoring, and returns you to the Locations list.') }}</p>
                    <dl class="mt-3 grid gap-2 text-xs text-gray-500 dark:text-gray-400 sm:grid-cols-2">
                        <div>{{ __('Google profile data: waiting, running, or synced') }}</div>
                        <div>{{ __('Review monitoring: waiting, running, or synced') }}</div>
                        <div>{{ __('SEO checks: waiting, running, or complete') }}</div>
                        <div>{{ __('SEO suggestions: waiting for data, running, or complete') }}</div>
                    </dl>
                </section>

                <div class="flex flex-wrap items-center justify-end gap-3">
                    <a href="{{ \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('index') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white">
                        {{ __('Cancel') }}
                    </a>
                    <button
                        type="button"
                        wire:click="saveAndAddAnother"
                        wire:loading.attr="disabled"
                        class="inline-flex items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 disabled:opacity-70 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                    >
                        {{ __('Save and add another location') }}
                    </button>
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        class="inline-flex items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:opacity-70 dark:focus:ring-offset-gray-900"
                    >
                        {{ __('Save location') }}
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
                        status(@js(__('Google location search is not available right now. You can try again, or add the location manually from More actions.')));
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
                    script.onerror = () => status(@js(__('Google location search is not available right now. You can try again, or add the location manually from More actions.')));
                    document.head.appendChild(script);
                    log('Google script requested.');
                }

                document.addEventListener('livewire:navigated', initAutocomplete);
            })();
        </script>
    @endif
</x-filament-panels::page>
