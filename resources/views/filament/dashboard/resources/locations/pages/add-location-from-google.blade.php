<x-filament-panels::page>
    @php
        $inputClass = 'block h-10 w-full rounded-lg border-gray-300 text-sm shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500';
        $searchInputClass = 'block h-10 w-full rounded-lg border-gray-300 pl-10 text-sm shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500';
        $inactiveInputClass = 'block h-10 w-full rounded-lg border-gray-200 bg-gray-50 text-sm text-gray-500 shadow-sm placeholder:text-gray-400 focus:border-gray-300 focus:ring-gray-300 dark:border-gray-800 dark:bg-gray-950/60 dark:text-gray-400 dark:placeholder:text-gray-600';
        $detailInputClass = filled($this->place_id) ? $inputClass : $inactiveInputClass;
    @endphp

    <div class="mx-auto max-w-3xl">
        <form wire:submit.prevent="save" class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="space-y-8">
                <section class="space-y-4">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary-50 text-xs font-semibold text-primary-700 ring-1 ring-primary-600/20 dark:bg-primary-500/10 dark:text-primary-200 dark:ring-primary-400/20">1</span>
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Search Google') }}</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Enter the business name or address customers see on Google.') }}</p>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <div wire:ignore>
                            <label for="place-search" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                {{ __('Business name or address') }}
                            </label>
                            <div class="relative z-20 mt-2" data-google-search>
                                <x-filament::icon icon="heroicon-o-magnifying-glass" class="pointer-events-none absolute left-3 top-2.5 h-5 w-5 text-gray-400" />
                                <input
                                    id="place-search"
                                    type="text"
                                    autocomplete="off"
                                    placeholder="{{ __('Rooftop Bars NYC') }}"
                                    class="{{ $searchInputClass }}"
                                >
                                <div
                                    id="google-places-results"
                                    data-google-results
                                    class="absolute left-0 right-0 top-full z-50 mt-1 hidden max-h-72 overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg ring-1 ring-black/5 dark:border-gray-700 dark:bg-gray-950"
                                ></div>
                            </div>
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Choose a Google result to fill the location details.') }}</p>

                            <div
                                id="google-places-status"
                                data-google-status
                                class="mt-2 hidden rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                            ></div>
                        </div>

                        @error('place_id')
                            <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div
                        id="google-places-selected"
                        data-google-selected
                        @class([
                            'rounded-lg border border-primary-200 bg-primary-50 px-3 py-2 text-sm text-primary-900 dark:border-primary-800 dark:bg-primary-950 dark:text-primary-100',
                            'hidden' => blank($this->place_id),
                        ])
                    >
                        <p class="font-medium">{{ __('Selected Google result') }}</p>
                        <p class="mt-1">{{ filled($this->name) ? $this->name : __('Location selected') }}</p>
                        @if (filled($this->formatted_address))
                            <p class="text-primary-700 dark:text-primary-200">{{ $this->formatted_address }}</p>
                        @endif
                    </div>
                </section>

                <section class="space-y-4 border-t border-gray-200 pt-6 dark:border-gray-800">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-gray-50 text-xs font-semibold text-gray-600 ring-1 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">2</span>
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Confirm details') }}</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('These details fill after you choose a Google result. You can edit missing details after saving.') }}</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div class="space-y-2">
                            <label for="business-name" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Business name') }}</label>
                            <input id="business-name" type="text" wire:model.live="name" placeholder="{{ __('Selected from Google') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2 md:col-span-2">
                            <label for="formatted_address" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Address') }}</label>
                            <input id="formatted_address" type="text" wire:model.live="formatted_address" placeholder="{{ __('Selected from Google') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2">
                            <label for="phone" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Phone') }}</label>
                            <input id="phone" type="text" wire:model.live="phone" placeholder="{{ __('Added when available') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2">
                            <label for="website" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                {{ __('Website') }}
                            </label>
                            <input id="website" type="url" wire:model.live="website" placeholder="{{ __('https://example.com') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2 md:col-span-2">
                            <label for="google_maps_url" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                {{ __('Google Maps URL') }}
                            </label>
                            <input id="google_maps_url" type="url" wire:model.live="google_maps_url" placeholder="{{ __('Added when available') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>
                    </div>
                </section>

                <input id="google_place_id" type="hidden" wire:model.live="place_id">
                <input id="lat" type="hidden" wire:model.live="latitude">
                <input id="lng" type="hidden" wire:model.live="longitude">
                <textarea id="address_components_json" wire:model.live="address_components_json" class="hidden"></textarea>
                <textarea id="raw_place_payload_json" wire:model.live="raw_place_payload_json" class="hidden"></textarea>

                <section class="space-y-4 border-t border-gray-200 pt-6 dark:border-gray-800">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-gray-50 text-xs font-semibold text-gray-600 ring-1 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">3</span>
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Save Location') }}</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('After saving, Greplio starts monitoring this location.') }}</p>
                        </div>
                    </div>

                    <label class="flex items-center gap-3 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" wire:model.live="update_existing" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950">
                        <span>{{ __('Update an existing location if this location is already in Greplio.') }}</span>
                    </label>

                    <p class="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800" title="{{ __('Monitoring may take a few minutes after the location is saved.') }}">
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
            </div>
        </form>
    </div>

    <script>
        (() => {
            const apiKey = @js($this->googleMapsBrowserKey());
            const debug = @js($this->debugGooglePlaces());
            const scriptId = 'greplio-google-places-script';
            const callbackName = 'greplioInitGooglePlacesAutocompletePage';
            const autocompleteFlag = 'greplioAutocompleteReady';
            const listenerFlag = 'greplioPlacesListenerReady';
            const unavailableMessage = [
                @js(__('Google search is unavailable right now.')),
                @js(__('Try again later or add the location manually.')),
            ].join(' ');
            const noResultsMessage = @js(__('No Google matches found. Try a different name or address, or add the location manually.'));
            const searchingMessage = @js(__('Searching Google...'));

            const log = (...args) => {
                if (debug) {
                    console.info('[Greplio Places]', ...args);
                }
            };

            const status = (message, tone = 'warning') => {
                const element = document.getElementById('google-places-status');

                if (!element) {
                    return;
                }

                if (!message) {
                    element.textContent = '';
                    element.classList.add('hidden');
                    return;
                }

                element.textContent = message;
                element.classList.toggle('border-gray-200', tone === 'neutral');
                element.classList.toggle('bg-gray-50', tone === 'neutral');
                element.classList.toggle('text-gray-700', tone === 'neutral');
                element.classList.toggle('border-amber-200', tone !== 'neutral');
                element.classList.toggle('bg-amber-50', tone !== 'neutral');
                element.classList.toggle('text-amber-900', tone !== 'neutral');
                element.classList.remove('hidden');
            };

            const clearResults = () => {
                const results = document.getElementById('google-places-results');

                if (!results) {
                    return;
                }

                results.innerHTML = '';
                results.classList.add('hidden');
            };

            const escapeHtml = (value) => {
                const div = document.createElement('div');
                div.textContent = value ?? '';

                return div.innerHTML;
            };

            const showSelected = (place) => {
                const selected = document.getElementById('google-places-selected');

                if (!selected) {
                    return;
                }

                const name = escapeHtml(place.name ?? @js(__('Location selected')));
                const address = escapeHtml(place.formatted_address ?? '');
                selected.innerHTML = `
                    <p class="font-medium">${@js(__('Selected Google result'))}</p>
                    <p class="mt-1">${name}</p>
                    ${address ? `<p class="text-primary-700 dark:text-primary-200">${address}</p>` : ''}
                `;
                selected.classList.remove('hidden');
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

            const fillFromPlace = (place) => {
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
                showSelected(safePayload);
                status('');
                clearResults();
            };

            const clearSelection = () => {
                setFieldValue('google_place_id', '');
                setFieldValue('business-name', '');
                setFieldValue('formatted_address', '');
                setFieldValue('phone', '');
                setFieldValue('website', '');
                setFieldValue('google_maps_url', '');
                setFieldValue('lat', '');
                setFieldValue('lng', '');
                setFieldValue('address_components_json', '');
                setFieldValue('raw_place_payload_json', '');

                const selected = document.getElementById('google-places-selected');

                if (selected) {
                    selected.classList.add('hidden');
                }
            };

            const initAutocomplete = () => {
                const searchInput = document.getElementById('place-search');
                const results = document.getElementById('google-places-results');

                if (!searchInput || !results) {
                    log('Search input not ready yet.');
                    return;
                }

                if (searchInput.dataset[autocompleteFlag] === '1') {
                    return;
                }

                searchInput.dataset[autocompleteFlag] = '1';

                if (!apiKey) {
                    searchInput.addEventListener('input', () => {
                        clearResults();
                        clearSelection();
                        status(searchInput.value.trim() === '' ? '' : unavailableMessage);
                    });

                    return;
                }

                if (!window.google?.maps?.places?.AutocompleteService || !window.google?.maps?.places?.PlacesService) {
                    searchInput.dataset[autocompleteFlag] = '0';
                    status(searchInput.value.trim() === '' ? '' : unavailableMessage);
                    log('Places library unavailable.');
                    return;
                }

                const autocompleteService = new window.google.maps.places.AutocompleteService();
                const placesService = new window.google.maps.places.PlacesService(document.createElement('div'));
                let requestNumber = 0;
                let debounceTimer = null;

                searchInput.addEventListener('input', () => {
                    window.clearTimeout(debounceTimer);
                    clearResults();
                    clearSelection();

                    const query = searchInput.value.trim();

                    if (query === '') {
                        status('');
                        return;
                    }

                    status(searchingMessage, 'neutral');

                    debounceTimer = window.setTimeout(() => {
                        const currentRequest = ++requestNumber;

                        autocompleteService.getPlacePredictions({
                            input: query,
                            types: ['establishment'],
                        }, (predictions, serviceStatus) => {
                            if (currentRequest !== requestNumber) {
                                return;
                            }

                            if (serviceStatus === window.google.maps.places.PlacesServiceStatus.ZERO_RESULTS) {
                                status(noResultsMessage);
                                return;
                            }

                            if (serviceStatus !== window.google.maps.places.PlacesServiceStatus.OK || !predictions?.length) {
                                status(unavailableMessage);
                                log('Prediction lookup failed.', serviceStatus);
                                return;
                            }

                            status('');
                            results.innerHTML = '';

                            predictions.forEach((prediction) => {
                                const button = document.createElement('button');
                                button.type = 'button';
                                button.className = 'block w-full px-3 py-2.5 text-left text-sm hover:bg-gray-50 focus:bg-gray-50 focus:outline-none dark:hover:bg-gray-900 dark:focus:bg-gray-900';
                                button.innerHTML = `
                                    <span class="block font-medium text-gray-950 dark:text-white">${escapeHtml(prediction.structured_formatting?.main_text ?? prediction.description)}</span>
                                    <span class="block text-gray-500 dark:text-gray-400">${escapeHtml(prediction.structured_formatting?.secondary_text ?? '')}</span>
                                `;
                                button.addEventListener('click', () => {
                                    status(searchingMessage, 'neutral');
                                    clearResults();

                                    placesService.getDetails({
                                        placeId: prediction.place_id,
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
                                    }, (place, detailsStatus) => {
                                        if (detailsStatus !== window.google.maps.places.PlacesServiceStatus.OK || !place?.place_id) {
                                            status(unavailableMessage);
                                            log('Place details lookup failed.', detailsStatus);
                                            return;
                                        }

                                        fillFromPlace(place);
                                    });
                                });
                                results.appendChild(button);
                            });

                            results.classList.remove('hidden');
                        });
                    }, 250);
                });

                log('Google suggestions initialized.');
            };

            window[callbackName] = () => {
                log('Google script loaded.');
                initAutocomplete();
            };

            if (apiKey && !window.google?.maps?.places?.AutocompleteService && !document.getElementById(scriptId)) {
                const script = document.createElement('script');
                script.id = scriptId;
                script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&libraries=places&callback=${callbackName}`;
                script.async = true;
                script.defer = true;
                script.onerror = () => {
                    const searchInput = document.getElementById('place-search');

                    status(searchInput?.value.trim() ? unavailableMessage : '');
                };
                document.head.appendChild(script);
                log('Google script requested.');
            } else {
                initAutocomplete();
            }

            if (document.documentElement.dataset[listenerFlag] !== '1') {
                document.documentElement.dataset[listenerFlag] = '1';
                document.addEventListener('livewire:navigated', initAutocomplete);
                document.addEventListener('greplio-google-place-reset', () => {
                    const searchInput = document.getElementById('place-search');

                    if (searchInput) {
                        searchInput.value = '';
                    }

                    status('');
                    clearResults();
                    clearSelection();
                });
            }
        })();
    </script>
</x-filament-panels::page>
