<x-filament-panels::page>
    <div class="mx-auto max-w-3xl space-y-6">
        <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="space-y-2">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Search Google') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Search Google, choose the matching location, then save.') }}
                </p>
            </div>

            <div
                id="google-places-status"
                class="mt-4 hidden rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
            ></div>

            <form wire:submit.prevent="save" class="mt-6 space-y-6">
                <section class="space-y-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Search Google') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Type the business name or address customers see on Google Maps.') }}</p>
                    </div>
                    <div class="space-y-2">
                        <label for="place-search" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                            {{ __('Business name or address') }}
                        </label>
                        <input
                            id="place-search"
                            type="text"
                            autocomplete="off"
                            wire:model.live="google_place_search"
                            placeholder="{{ __('Type a business name or address, e.g. Rooftop Bars NYC') }}"
                            class="block h-12 w-full rounded-lg border-gray-300 text-base shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500"
                        >
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Select a Google result to fill the details below.') }}
                        </p>
                        @error('place_id')
                            <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>
                </section>

                <section class="space-y-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Confirm details') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Details fill after you select a Google result.') }}</p>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="space-y-2">
                        <label for="business-name" class="flex items-center gap-1 text-sm font-medium text-gray-900 dark:text-gray-100">
                            <span>{{ __('Business name') }}</span>
                            <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-300" title="{{ __('From the selected Google result.') }}">?</span>
                        </label>
                        <input id="business-name" type="text" wire:model.live="name" placeholder="{{ __('Selected from Google') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                    </div>

                    <div class="space-y-2 md:col-span-2">
                        <label for="formatted_address" class="flex items-center gap-1 text-sm font-medium text-gray-900 dark:text-gray-100">
                            <span>{{ __('Address') }}</span>
                            <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-300" title="{{ __('From the selected Google result.') }}">?</span>
                        </label>
                        <input id="formatted_address" type="text" wire:model.live="formatted_address" placeholder="{{ __('Selected from Google') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                    </div>

                    <div class="space-y-2">
                        <label for="phone" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Phone') }}</label>
                        <input id="phone" type="text" wire:model.live="phone" placeholder="{{ __('Added when available') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                    </div>

                    <div class="space-y-2">
                        <label for="website" class="flex items-center gap-1 text-sm font-medium text-gray-900 dark:text-gray-100">
                            <span>{{ __('Website') }}</span>
                            <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-300" title="{{ __('Optional. You can update this later.') }}">?</span>
                        </label>
                        <input id="website" type="url" wire:model.live="website" placeholder="{{ __('https://example.com') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                    </div>

                    <div class="space-y-2 md:col-span-2">
                        <label for="google_maps_url" class="flex items-center gap-1 text-sm font-medium text-gray-900 dark:text-gray-100">
                            <span>{{ __('Google Maps URL') }}</span>
                            <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-300" title="{{ __('Used as a fallback review link.') }}">?</span>
                        </label>
                        <input id="google_maps_url" type="url" wire:model.live="google_maps_url" placeholder="{{ __('Added when available') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                    </div>
                    </div>

                    <details class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                        <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Advanced details') }}</summary>
                        <input id="google_place_id" type="hidden" wire:model.live="place_id">
                        <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-3">
                            <div class="space-y-2">
                                <label for="lat" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Latitude') }}</label>
                                <input id="lat" type="number" step="any" wire:model.live="latitude" placeholder="{{ __('Added when available') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                            </div>
                            <div class="space-y-2">
                                <label for="lng" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Longitude') }}</label>
                                <input id="lng" type="number" step="any" wire:model.live="longitude" placeholder="{{ __('Added when available') }}" class="block h-11 w-full rounded-lg border-gray-300 shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500">
                            </div>
                        </div>
                    </details>
                </section>

                <textarea id="address_components_json" wire:model.live="address_components_json" class="hidden"></textarea>
                <textarea id="raw_place_payload_json" wire:model.live="raw_place_payload_json" class="hidden"></textarea>

                <label class="flex items-center gap-3 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" wire:model.live="update_existing" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950">
                    <span>{{ __('Update an existing location if this location is already in Greplio.') }}</span>
                </label>

                <section class="rounded-md border border-gray-200 p-4 dark:border-gray-800">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Save Location') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('After saving, Greplio starts monitoring this location.') }}</p>
                    <p class="mt-3 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Greplio will import Google profile data, monitor reviews, and prepare SEO suggestions.') }}
                    </p>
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
                        {{ __('Save Location') }}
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
                const listenerFlag = 'greplioSearchListenerReady';
                let userTypedSearch = false;
                let scriptFailed = false;
                const unavailableMessage = [
                    @js(__('Google search is unavailable right now.')),
                    @js(__('Try again later or add the location manually.')),
                ].join(' ');
                const noResultsMessage = [
                    @js(__('No matches found.')),
                    @js(__('Try a different name or address, or add manually.')),
                ].join(' ');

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

                const hideStatus = () => {
                    const element = document.getElementById('google-places-status');

                    if (!element) {
                        return;
                    }

                    element.textContent = '';
                    element.classList.add('hidden');
                };

                const showUnavailableIfUserSearched = () => {
                    if (userTypedSearch) {
                        status(unavailableMessage);
                    }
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

                    if (searchInput.dataset[listenerFlag] !== '1') {
                        searchInput.dataset[listenerFlag] = '1';
                        searchInput.addEventListener('input', (event) => {
                            userTypedSearch = event.target.value.trim().length > 0;

                            if (!userTypedSearch) {
                                hideStatus();
                                return;
                            }

                            if (scriptFailed || !window.google?.maps?.places?.Autocomplete) {
                                showUnavailableIfUserSearched();
                            }
                        });
                    }

                    if (searchInput.dataset[autocompleteFlag] === '1') {
                        return;
                    }

                    if (!window.google?.maps?.places?.Autocomplete) {
                        showUnavailableIfUserSearched();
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

                        if (!place.place_id) {
                            status(noResultsMessage);
                            return;
                        }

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
                        hideStatus();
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
                    script.onerror = () => {
                        scriptFailed = true;
                        showUnavailableIfUserSearched();
                    };
                    document.head.appendChild(script);
                    log('Google script requested.');
                }

                document.addEventListener('livewire:navigated', initAutocomplete);
            })();
        </script>
    @endif
</x-filament-panels::page>
