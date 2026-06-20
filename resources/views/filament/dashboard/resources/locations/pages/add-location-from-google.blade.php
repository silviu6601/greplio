<x-filament-panels::page>
    @php
        $inputClass = 'block h-10 w-full rounded-md border-gray-300 text-sm shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500';
        $searchInputClass = 'block h-12 w-full rounded-md border-gray-300 pl-10 text-base shadow-sm placeholder:text-gray-400 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500';
        $inactiveInputClass = 'block h-10 w-full rounded-md border-gray-200 bg-gray-50 text-sm text-gray-500 shadow-sm placeholder:text-gray-400 focus:border-gray-300 focus:ring-gray-300 dark:border-gray-800 dark:bg-gray-950/60 dark:text-gray-400 dark:placeholder:text-gray-600';
        $readonlyInputClass = 'block h-10 w-full rounded-md border-gray-300 bg-gray-50 text-sm shadow-sm placeholder:text-gray-400 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder:text-gray-500';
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
                        <label for="place-search" class="flex items-center gap-1.5 text-sm font-medium text-gray-900 dark:text-gray-100" title="{{ __('Use the name customers see on Google Maps.') }}">
                            {{ __('Business name or address') }}
                            <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-400">?</span>
                        </label>
                        <div class="relative">
                            <x-filament::icon icon="heroicon-o-magnifying-glass" class="pointer-events-none absolute left-3 top-3.5 h-5 w-5 text-gray-400" />
                            <input
                                id="place-search"
                                type="text"
                                autocomplete="off"
                                wire:model.live="google_place_search"
                                placeholder="{{ __('Rooftop Bars NYC') }}"
                                title="{{ __('Use the name customers see on Google Maps.') }}"
                                class="{{ $searchInputClass }}"
                            >
                        </div>
                        @error('place_id')
                            <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                        @enderror
                    </div>

                    @if (blank($this->googleMapsBrowserKey()))
                        <div class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                            <p>{{ __('Google search is unavailable right now. Try again later or add the location manually.') }}</p>
                            @if ($this->canSeeGoogleAdminNote())
                                <p class="mt-1 font-medium">{{ __('Admin note: check Maps JavaScript API and Places API browser key.') }}</p>
                            @endif
                        </div>
                    @else
                        <div
                            id="google-places-status"
                            class="hidden rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                        ></div>
                    @endif
                </section>

                <section class="space-y-4 border-t border-gray-200 pt-6 dark:border-gray-800">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-gray-50 text-xs font-semibold text-gray-600 ring-1 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">2</span>
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Confirm details') }}</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('We will fill these after you choose a Google result.') }}</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div class="space-y-2">
                            <label for="business-name" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Business name') }}</label>
                            <input id="business-name" type="text" wire:model.live="name" placeholder="{{ __('Selected from Google') }}" title="{{ __('This should match the public name customers recognize.') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2 md:col-span-2">
                            <label for="formatted_address" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Address') }}</label>
                            <input id="formatted_address" type="text" wire:model.live="formatted_address" placeholder="{{ __('Selected from Google') }}" title="{{ __('Confirm the address before saving.') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2">
                            <label for="phone" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Phone') }}</label>
                            <input id="phone" type="text" wire:model.live="phone" placeholder="{{ __('Added when available') }}" title="{{ __('Optional. You can add or edit this later.') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2">
                            <label for="website" class="flex items-center gap-1.5 text-sm font-medium text-gray-900 dark:text-gray-100" title="{{ __('Optional. You can add or edit this later.') }}">
                                {{ __('Website') }}
                                <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-400">?</span>
                            </label>
                            <input id="website" type="url" wire:model.live="website" placeholder="{{ __('https://example.com') }}" title="{{ __('Optional. You can add or edit this later.') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>

                        <div class="space-y-2 md:col-span-2">
                            <label for="google_maps_url" class="flex items-center gap-1.5 text-sm font-medium text-gray-900 dark:text-gray-100" title="{{ __('Used as a fallback review link when a separate review URL is unavailable.') }}">
                                {{ __('Google Maps URL') }}
                                <span class="inline-flex h-4 w-4 items-center justify-center rounded-full bg-gray-100 text-[10px] font-semibold text-gray-500 dark:bg-gray-800 dark:text-gray-400">?</span>
                            </label>
                            <input id="google_maps_url" type="url" wire:model.live="google_maps_url" placeholder="{{ __('Added when available') }}" title="{{ __('Used as a fallback review link when a separate review URL is unavailable.') }}" class="{{ $detailInputClass }}" @readonly(blank($this->place_id))>
                        </div>
                    </div>

                    <details class="rounded-md border border-gray-200 bg-gray-50/60 p-3 dark:border-gray-800 dark:bg-gray-950/30">
                        <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('Advanced details') }}</summary>
                        <div class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-3">
                            <div class="space-y-2">
                                <label for="google_place_id" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Place ID') }}</label>
                                <input id="google_place_id" type="text" wire:model.live="place_id" readonly placeholder="{{ __('Filled from Google') }}" class="{{ $readonlyInputClass }}">
                            </div>
                            <div class="space-y-2">
                                <label for="lat" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Latitude') }}</label>
                                <input id="lat" type="number" step="any" wire:model.live="latitude" placeholder="{{ __('Filled from Google') }}" class="{{ $inputClass }}">
                            </div>
                            <div class="space-y-2">
                                <label for="lng" class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Longitude') }}</label>
                                <input id="lng" type="number" step="any" wire:model.live="longitude" placeholder="{{ __('Filled from Google') }}" class="{{ $inputClass }}">
                            </div>
                        </div>
                    </details>
                </section>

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

                    <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800" title="{{ __('Monitoring may take a few minutes after the location is saved.') }}">
                        {{ __('After saving, Greplio will import Google profile data, monitor reviews, and prepare SEO suggestions.') }}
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
                        status(@js(__('Google search is unavailable right now. Try again later or add the location manually.')));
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
                    script.onerror = () => status(@js(__('Google search is unavailable right now. Try again later or add the location manually.')));
                    document.head.appendChild(script);
                    log('Google script requested.');
                }

                document.addEventListener('livewire:navigated', initAutocomplete);
            })();
        </script>
    @endif
</x-filament-panels::page>
