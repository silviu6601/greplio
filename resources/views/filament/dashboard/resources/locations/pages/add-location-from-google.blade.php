<x-filament-panels::page>
    @php
        $hasSelectedGoogleResult = filled($this->place_id);
        $inputClass = 'block h-11 w-full rounded-lg border-gray-300 text-sm shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 disabled:border-gray-200 disabled:bg-gray-50 disabled:text-gray-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500 dark:disabled:border-gray-800 dark:disabled:bg-gray-900 dark:disabled:text-gray-400';
        $tooltipClass = 'inline-flex h-4 w-4 items-center justify-center rounded-full border border-gray-300 text-[10px] font-semibold text-gray-500 dark:border-gray-600 dark:text-gray-400';
    @endphp

    <div class="mx-auto max-w-3xl space-y-5">
        <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <form wire:submit.prevent="save" class="space-y-5">
                <section class="space-y-4">
                    <div>
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Search Google') }}</h2>
                    </div>

                    @unless ($hasSelectedGoogleResult)
                        <div class="space-y-2">
                            <label for="place-search" class="block text-sm font-medium text-gray-900 dark:text-gray-100">
                                {{ __('Business name or address') }}
                            </label>
                            <input
                                id="place-search"
                                type="text"
                                autocomplete="off"
                                wire:model.live="google_place_search"
                                placeholder="{{ __('Rooftop Bars NYC') }}"
                                class="{{ $inputClass }} text-base"
                            >
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('Use the name or address customers see on Google Maps.') }}
                            </p>
                            @error('place_id')
                                <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                            @enderror
                        </div>

                        <div
                            id="google-places-status"
                            class="hidden rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700 dark:border-gray-800 dark:bg-gray-950/40 dark:text-gray-300"
                            role="status"
                            aria-live="polite"
                        ></div>

                        <div
                            id="google-places-suggestions"
                            class="hidden divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white shadow-sm dark:divide-gray-800 dark:border-gray-800 dark:bg-gray-950"
                        ></div>

                        <a href="{{ \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('create') }}" class="inline-flex items-center text-sm font-medium text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white">
                            {{ __('Add manually') }}
                        </a>

                        <input id="google_place_id" type="hidden" wire:model.live="place_id">
                        <input id="business-name" type="hidden" wire:model.live="name">
                        <input id="formatted_address" type="hidden" wire:model.live="formatted_address">
                        <input id="phone" type="hidden" wire:model.live="phone">
                        <input id="website" type="hidden" wire:model.live="website">
                        <input id="google_maps_url" type="hidden" wire:model.live="google_maps_url">
                        <input id="lat" type="hidden" wire:model.live="latitude">
                        <input id="lng" type="hidden" wire:model.live="longitude">
                        <textarea id="address_components_json" wire:model.live="address_components_json" class="hidden"></textarea>
                        <textarea id="raw_place_payload_json" wire:model.live="raw_place_payload_json" class="hidden"></textarea>
                    @else
                        <div class="rounded-lg border border-primary-200 bg-primary-50 p-4 dark:border-primary-900 dark:bg-primary-950/30">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div class="space-y-1">
                                    <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $this->name ?: __('Selected from Google') }}</p>
                                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ $this->formatted_address ?: __('Selected from Google') }}</p>
                                </div>
                                <button
                                    type="button"
                                    wire:click="changeGoogleResult"
                                    class="text-left text-sm font-medium text-primary-700 hover:text-primary-900 dark:text-primary-300 dark:hover:text-primary-200"
                                >
                                    {{ __('Change') }}
                                </button>
                            </div>
                        </div>
                    @endunless
                </section>

                @if ($hasSelectedGoogleResult)
                    <section class="space-y-4 border-t border-gray-200 pt-5 dark:border-gray-800">
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Confirm details') }}</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Review the details before saving. You can edit missing details later.') }}</p>
                        </div>

                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div class="space-y-2">
                                <label for="business-name" class="flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-gray-100">
                                    <span>{{ __('Business name') }}</span>
                                    <span class="{{ $tooltipClass }}" title="{{ __('Imported from the selected Google result.') }}">?</span>
                                </label>
                                <input id="business-name" type="text" wire:model.live="name" placeholder="{{ __('Selected from Google') }}" class="{{ $inputClass }}">
                            </div>

                            <div class="space-y-2 md:col-span-2">
                                <label for="formatted_address" class="flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-gray-100">
                                    <span>{{ __('Address') }}</span>
                                    <span class="{{ $tooltipClass }}" title="{{ __('Imported from the selected Google result.') }}">?</span>
                                </label>
                                <input id="formatted_address" type="text" wire:model.live="formatted_address" placeholder="{{ __('Selected from Google') }}" class="{{ $inputClass }}">
                            </div>

                            <div class="space-y-2">
                                <label for="phone" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Phone') }}</label>
                                <input id="phone" type="text" wire:model.live="phone" placeholder="{{ __('Added when available') }}" class="{{ $inputClass }}">
                            </div>

                            <div class="space-y-2">
                                <label for="website" class="flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-gray-100">
                                    <span>{{ __('Website') }}</span>
                                    <span class="{{ $tooltipClass }}" title="{{ __('Optional. You can update this later.') }}">?</span>
                                </label>
                                <input id="website" type="url" wire:model.live="website" placeholder="{{ __('https://example.com') }}" class="{{ $inputClass }}">
                            </div>

                            <div class="space-y-2 md:col-span-2">
                                <label for="google_maps_url" class="flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-gray-100">
                                    <span>{{ __('Google Maps URL') }}</span>
                                    <span class="{{ $tooltipClass }}" title="{{ __('Used as a fallback review link.') }}">?</span>
                                </label>
                                <input id="google_maps_url" type="url" wire:model.live="google_maps_url" placeholder="{{ __('Added when available') }}" class="{{ $inputClass }}">
                            </div>
                        </div>

                        <details class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <summary class="cursor-pointer text-sm font-medium text-gray-600 dark:text-gray-300">{{ __('Advanced details') }}</summary>
                            <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div class="space-y-2">
                                    <label for="lat" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Latitude') }}</label>
                                    <input id="lat" type="number" step="any" wire:model.live="latitude" placeholder="{{ __('Added when available') }}" class="{{ $inputClass }}">
                                </div>
                                <div class="space-y-2">
                                    <label for="lng" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Longitude') }}</label>
                                    <input id="lng" type="number" step="any" wire:model.live="longitude" placeholder="{{ __('Added when available') }}" class="{{ $inputClass }}">
                                </div>
                            </div>
                        </details>
                    </section>

                    <section class="space-y-4 border-t border-gray-200 pt-5 dark:border-gray-800">
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Save Location') }}</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('After saving, Greplio starts monitoring this location.') }}</p>
                        </div>
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('Greplio will import Google profile data, monitor reviews, and prepare SEO suggestions.') }}
                        </p>
                        <label class="flex items-center gap-3 text-sm text-gray-700 dark:text-gray-200">
                            <input type="checkbox" wire:model.live="update_existing" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950">
                            <span>{{ __('Update an existing location if this location is already in Greplio.') }}</span>
                        </label>
                    </section>

                    <div class="flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 pt-5 dark:border-gray-800">
                        <a href="{{ \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('index') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white">
                            {{ __('Cancel') }}
                        </a>
                        <button
                            type="button"
                            wire:click="saveAndAddAnother"
                            wire:loading.attr="disabled"
                            class="inline-flex h-10 items-center justify-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 disabled:opacity-70 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                        >
                            {{ __('Save and add another location') }}
                        </button>
                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            class="inline-flex h-10 items-center justify-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:opacity-70 dark:focus:ring-offset-gray-900"
                        >
                            {{ __('Save Location') }}
                        </button>
                    </div>
                @endif
            </form>
        </div>
    </div>

    <script>
        (() => {
            const apiKey = @js($this->googleMapsBrowserKey());
            const debug = @js($this->debugGooglePlaces());
            const scriptId = 'greplio-google-places-script';
            const callbackName = 'greplioInitGooglePlacesSearchPage';
            const unavailableMessage = [
                @js(__('Google search is unavailable right now.')),
                @js(__('Try again later or add the location manually.')),
            ].join(' ');
            const noResultsMessage = [
                @js(__('No Google matches')),
                @js(__('found.')),
                @js(__('Try a different name or address, or add the location manually.')),
            ].join(' ');
            const searchingMessage = [
                @js(__('Searching')),
                @js(__('Google...')),
            ].join(' ');

            let autocompleteService = null;
            let placesService = null;
            let debounceTimer = null;
            let loadFailed = false;
            let searchAttempted = false;

            const log = (...args) => {
                if (debug) {
                    console.info('[Greplio Places]', ...args);
                }
            };

            const element = (id) => document.getElementById(id);

            const showStatus = (message, tone = 'neutral') => {
                const status = element('google-places-status');

                if (!status) {
                    return;
                }

                status.textContent = message;
                status.classList.remove('hidden', 'border-amber-200', 'bg-amber-50', 'text-amber-900', 'dark:border-amber-800', 'dark:bg-amber-950', 'dark:text-amber-100');

                if (tone === 'error') {
                    status.classList.add('border-amber-200', 'bg-amber-50', 'text-amber-900', 'dark:border-amber-800', 'dark:bg-amber-950', 'dark:text-amber-100');
                }
            };

            const hideStatus = () => element('google-places-status')?.classList.add('hidden');

            const hideSuggestions = () => {
                const suggestions = element('google-places-suggestions');

                if (!suggestions) {
                    return;
                }

                suggestions.innerHTML = '';
                suggestions.classList.add('hidden');
            };

            const setFieldValue = (id, value) => {
                const field = element(id);

                if (!field) {
                    return;
                }

                field.value = value ?? '';
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            };

            const selectPrediction = (prediction, button) => {
                if (!placesService) {
                    showStatus(unavailableMessage, 'error');
                    return;
                }

                button.disabled = true;
                button.classList.add('bg-primary-50', 'dark:bg-primary-950/30');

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
                }, (place, status) => {
                    if (status !== window.google.maps.places.PlacesServiceStatus.OK || !place) {
                        showStatus(unavailableMessage, 'error');
                        button.disabled = false;
                        return;
                    }

                    const latitude = place.geometry?.location?.lat?.();
                    const longitude = place.geometry?.location?.lng?.();
                    const safePayload = {
                        place_id: place.place_id ?? prediction.place_id ?? null,
                        name: place.name ?? prediction.structured_formatting?.main_text ?? null,
                        formatted_address: place.formatted_address ?? prediction.description ?? null,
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
                        source: 'google_places_search',
                    };

                    setFieldValue('place-search', safePayload.name);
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
                    hideSuggestions();
                });
            };

            const renderSuggestions = (predictions) => {
                const suggestions = element('google-places-suggestions');

                if (!suggestions) {
                    return;
                }

                suggestions.innerHTML = '';

                predictions.forEach((prediction) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'block w-full px-4 py-3 text-left hover:bg-gray-50 focus:bg-gray-50 focus:outline-none dark:hover:bg-gray-900 dark:focus:bg-gray-900';

                    const name = document.createElement('span');
                    name.className = 'block text-sm font-medium text-gray-950 dark:text-white';
                    name.textContent = prediction.structured_formatting?.main_text ?? prediction.description;

                    const address = document.createElement('span');
                    address.className = 'mt-0.5 block text-sm text-gray-500 dark:text-gray-400';
                    address.textContent = prediction.structured_formatting?.secondary_text ?? prediction.description;

                    button.append(name, address);
                    button.addEventListener('click', () => selectPrediction(prediction, button));
                    suggestions.append(button);
                });

                suggestions.classList.remove('hidden');
            };

            const ensureGoogleReady = () => {
                if (autocompleteService) {
                    return true;
                }

                if (!window.google?.maps?.places?.AutocompleteService || !window.google?.maps?.places?.PlacesService) {
                    return false;
                }

                autocompleteService = new window.google.maps.places.AutocompleteService();
                placesService = new window.google.maps.places.PlacesService(document.createElement('div'));

                return true;
            };

            const runSearch = (query) => {
                searchAttempted = true;
                hideSuggestions();

                if (query.length < 2) {
                    hideStatus();
                    return;
                }

                if (loadFailed || !ensureGoogleReady()) {
                    showStatus(unavailableMessage, 'error');
                    return;
                }

                showStatus(searchingMessage);

                autocompleteService.getPlacePredictions({
                    input: query,
                    types: ['establishment'],
                }, (predictions, status) => {
                    if (status === window.google.maps.places.PlacesServiceStatus.ZERO_RESULTS || !predictions?.length) {
                        showStatus(noResultsMessage);
                        return;
                    }

                    if (status !== window.google.maps.places.PlacesServiceStatus.OK) {
                        showStatus(unavailableMessage, 'error');
                        return;
                    }

                    hideStatus();
                    renderSuggestions(predictions);
                });
            };

            const bindSearchInput = () => {
                const searchInput = element('place-search');

                if (!searchInput || searchInput.dataset.greplioSearchBound === '1') {
                    return;
                }

                searchInput.dataset.greplioSearchBound = '1';
                searchInput.addEventListener('input', (event) => {
                    window.clearTimeout(debounceTimer);
                    debounceTimer = window.setTimeout(() => runSearch(event.target.value.trim()), 300);
                });
            };

            window[callbackName] = () => {
                log('Google script loaded.');
                ensureGoogleReady();
                bindSearchInput();
            };

            bindSearchInput();

            if (!apiKey) {
                loadFailed = true;
                return;
            }

            if (window.google?.maps?.places?.AutocompleteService) {
                ensureGoogleReady();
                return;
            }

            if (!document.getElementById(scriptId)) {
                const script = document.createElement('script');
                script.id = scriptId;
                script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&libraries=places&callback=${callbackName}`;
                script.async = true;
                script.defer = true;
                script.onerror = () => {
                    loadFailed = true;

                    if (searchAttempted) {
                        showStatus(unavailableMessage, 'error');
                    }
                };
                document.head.appendChild(script);
                log('Google script requested.');
            }

            document.addEventListener('livewire:navigated', bindSearchInput);
        })();
    </script>
</x-filament-panels::page>
