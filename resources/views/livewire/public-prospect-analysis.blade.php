<div class="mx-auto w-full max-w-3xl">
    @if (session('free_audit_error'))
        <div class="mb-6 rounded-xl bg-red-100 px-4 py-3 text-base text-red-900" role="alert">
            <p>{{ session('free_audit_error') }}</p>
        </div>
    @endif

    <nav class="mb-8" aria-label="Audit steps">
        <ol class="grid grid-cols-4 gap-2">
            @foreach ([
                1 => 'Find your business',
                2 => 'Review search focus',
                3 => 'Analyze your business',
                4 => 'View your growth report',
            ] as $number => $label)
                @php($state = $step > $number ? 'done' : ($step === $number ? 'active' : 'pending'))
                <li class="min-w-0">
                    <span class="flex items-center gap-2">
                        <span @class([
                            'flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold',
                            'bg-primary-600 text-white' => in_array($state, ['done', 'active'], true),
                            'bg-gray-200 text-gray-500' => $state === 'pending',
                        ])>
                            {{ $state === 'done' ? '✓' : $number }}
                        </span>
                        <span @class([
                            'truncate text-xs font-semibold sm:text-sm',
                            'text-gray-900' => in_array($state, ['done', 'active'], true),
                            'text-gray-500' => $state === 'pending',
                        ])>{{ $label }}</span>
                    </span>
                </li>
            @endforeach
        </ol>
    </nav>

    @if ($step === 1)
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-8" aria-labelledby="step-one-heading">
            <p class="text-xs font-bold uppercase tracking-[0.12em] text-gray-500">Step 1 · Find your business</p>
            <h1 id="step-one-heading" class="mt-2 text-3xl font-bold tracking-tight text-gray-950 sm:text-4xl">Get your free Google Business Profile audit.</h1>
            <p class="mt-3 text-base leading-7 text-gray-700">Discover what you can improve to attract more local customers.</p>

            <div class="mt-6" x-data="freeAuditSearch()" x-init="initAutocomplete()">
                @if ($placesEnabled)
                    <label for="prospect-place" class="block text-sm font-semibold text-gray-950">Search for your business</label>
                    <div class="relative mt-2">
                        <input
                            id="prospect-place"
                            x-ref="placeInput"
                            type="text"
                            autocomplete="off"
                            role="combobox"
                            aria-expanded="false"
                            aria-controls="prospect-place-listbox"
                            placeholder="Search for your business by name or address"
                            class="min-h-12 w-full rounded-xl border border-gray-300 bg-white px-4 py-3 pr-12 text-base text-gray-900 outline-none transition placeholder:text-gray-500 focus:border-primary-600 focus:ring-4 focus:ring-primary-100"
                            aria-describedby="prospect-place-help"
                        >
                        <svg class="pointer-events-none absolute right-4 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                    </div>
                    <p id="prospect-place-help" class="mt-2 text-sm text-gray-500">Start typing your business name, then select the matching location.</p>
                @else
                    <p class="rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">Business search is unavailable right now.</p>
                @endif

                <input type="hidden" wire:model="placeId">
                <input type="hidden" wire:model="placeName">
                <input type="hidden" wire:model="placeAddress">
                <input type="hidden" wire:model="placeCity">

                <template x-if="selectedName">
                    <div class="mt-5 rounded-xl border border-primary-200 bg-primary-50 p-4">
                        <p class="font-bold text-gray-950 break-words" x-text="selectedName"></p>
                        <p class="mt-1 text-sm text-gray-700 break-words" x-text="selectedAddress"></p>
                        <button type="button" class="mt-2 text-sm font-bold text-primary-700" x-on:click="clearPlace()">Change business</button>
                    </div>
                </template>

                <template x-if="initError">
                    <p class="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800" x-text="initError" role="alert"></p>
                </template>

                @error('placeId') <p class="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800">{{ $message }}</p> @enderror
                @error('search') <p class="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p> @enderror

                <div class="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <button
                        type="button"
                        wire:click="changeBusiness"
                        class="inline-flex min-h-12 items-center justify-center rounded-xl px-4 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-700"
                    >
                        Start over
                    </button>
                    <button
                        type="button"
                        wire:click="continueToFocus"
                        aria-label="Get my free audit"
                        wire:loading.attr="disabled"
                        wire:target="continueToFocus"
                        x-bind:disabled="!$wire.placeId"
                        class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-primary-600 px-6 py-3 text-base font-bold text-white shadow-sm transition hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
                    >
                        <span wire:loading.remove wire:target="continueToFocus">Continue</span>
                        <span wire:loading wire:target="continueToFocus">Finding your business…</span>
                    </button>
                </div>
            </div>
        </section>
    @endif

    @if ($step === 2)
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-8" aria-labelledby="step-two-heading">
            <p class="text-xs font-bold uppercase tracking-[0.12em] text-gray-500">Step 2 · Review search focus</p>
            <h2 id="step-two-heading" class="mt-2 text-2xl font-bold tracking-tight text-gray-950 sm:text-3xl">{{ $placeName }}</h2>
            @if ($placeAddress)
                <p class="mt-1 text-base text-gray-700">{{ $placeAddress }}</p>
            @endif

            @if ($focusStatus === 'discovering')
                <div class="mt-6 rounded-xl border border-gray-200 bg-gray-50 p-5" wire:poll.2s="refreshFocus" aria-live="polite">
                    <div class="flex items-center gap-3">
                        <span class="h-4 w-4 animate-pulse rounded-full bg-primary-600" aria-hidden="true"></span>
                        <p class="text-base font-semibold text-gray-950">Finding the searches that matter for your business…</p>
                    </div>
                    <p class="mt-2 text-sm text-gray-600">I'm reviewing public profile information and real local search demand. This usually takes under a minute.</p>
                </div>
            @elseif ($focusStatus === 'failed')
                <div class="mt-6 rounded-xl border border-red-200 bg-red-50 p-5" role="alert">
                    <h3 class="text-base font-bold text-red-900">I couldn't prepare search recommendations.</h3>
                    <p class="mt-1 text-sm text-red-800">{{ $focusError }}</p>
                    <button type="button" wire:click="retryFocus" class="mt-3 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-2.5 text-base font-bold text-white">Try again</button>
                </div>
            @elseif ($focusStatus === 'ready')
                <div class="mt-6 space-y-5">
                    <div>
                        <h3 class="text-base font-semibold text-gray-950">Recommended searches</h3>
                        <p class="mt-1 text-sm text-gray-600">Choose up to three. Demand shown is from Google keyword data for the local area where available; no figure is invented.</p>
                    </div>

                    <div class="space-y-3" role="group" aria-label="Priority searches">
                        @forelse ($focusKeywords as $index => $keyword)
                            <div @class(['rounded-xl border p-4', 'border-primary-300 bg-primary-50' => $keyword['selected'] ?? false, 'border-gray-200 bg-white' => ! ($keyword['selected'] ?? false)])>
                                <div class="flex items-start justify-between gap-3">
                                    <label class="flex min-w-0 items-start gap-3">
                                        <input type="checkbox" class="mt-1 h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" wire:click="toggleKeyword({{ $index }})" @checked($keyword['selected'] ?? false)>
                                        <span class="min-w-0">
                                            <span class="block text-base font-bold leading-6 text-gray-950 break-words">{{ $keyword['keyword'] }}</span>
                                            <span class="mt-1 block text-sm text-gray-600">
                                                @if (is_int($keyword['search_volume_local'] ?? null))
                                                    Local demand: {{ number_format($keyword['search_volume_local']) }}/mo
                                                @elseif (is_int($keyword['search_volume_national'] ?? null))
                                                    National demand: {{ number_format($keyword['search_volume_national']) }}/mo
                                                @else
                                                    Demand not shown
                                                @endif
                                                · {{ ($keyword['provenance'] ?? '') === 'owner_added' ? 'added by you' : 'recommended' }}
                                            </span>
                                        </span>
                                    </label>
                                    <button type="button" wire:click="removeKeyword({{ $index }})" class="rounded-lg px-2 py-1 text-sm font-bold text-gray-500 hover:bg-gray-100 hover:text-gray-900" aria-label="Remove {{ $keyword['keyword'] }}">Remove</button>
                                </div>
                            </div>
                        @empty
                            <p class="rounded-xl bg-gray-50 p-4 text-sm text-gray-600">No recommendations are available. Add a search below.</p>
                        @endforelse
                    </div>

                    <div>
                        <label for="new-keyword" class="block text-sm font-semibold text-gray-950">Add a relevant search</label>
                        <div class="mt-2 flex gap-2">
                            <input id="new-keyword" type="text" wire:model="newKeyword" maxlength="120" class="min-h-12 w-full rounded-xl border border-gray-300 px-4 py-3 text-base outline-none focus:border-primary-600 focus:ring-4 focus:ring-primary-100" placeholder="e.g. emergency plumber Chicago">
                            <button type="button" wire:click="addKeyword" class="inline-flex min-h-12 shrink-0 items-center justify-center rounded-xl bg-primary-600 px-5 text-base font-bold text-white">Add</button>
                        </div>
                        @error('newKeyword') <p class="mt-2 text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="geo-locality" class="block text-sm font-semibold text-gray-950">Search area</label>
                            <input id="geo-locality" type="text" wire:model="geoLocality" maxlength="160" class="mt-2 min-h-12 w-full rounded-xl border border-gray-300 px-4 py-3 text-base outline-none focus:border-primary-600 focus:ring-4 focus:ring-primary-100">
                            <p class="mt-2 text-sm text-gray-500">City or service area used for local measurements.</p>
                        </div>
                        <div>
                            <label for="geo-radius" class="block text-sm font-semibold text-gray-950">Radius</label>
                            <select id="geo-radius" wire:model="geoRadius" wire:change="saveGeo" class="mt-2 min-h-12 w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-base outline-none focus:border-primary-600 focus:ring-4 focus:ring-primary-100">
                                @foreach ([5, 10, 15, 25] as $miles)
                                    <option value="{{ $miles }}">{{ $miles }} miles</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    @if ($focusError)
                        <p class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ $focusError }}</p>
                    @endif

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <button type="button" wire:click="changeBusiness" class="inline-flex min-h-12 items-center justify-center rounded-xl px-4 py-3 text-base font-bold text-gray-700 hover:bg-gray-100">Back</button>
                        <button type="button" wire:click="startAnalysis" wire:loading.attr="disabled" wire:target="startAnalysis" class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-primary-600 px-6 py-3 text-base font-bold text-white shadow-sm hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto">
                            <span wire:loading.remove wire:target="startAnalysis">Analyze my business</span>
                            <span wire:loading wire:target="startAnalysis">Starting analysis…</span>
                        </button>
                    </div>
                </div>
            @endif
        </section>
    @endif

    @if ($step === 3)
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-8" aria-labelledby="step-three-heading" aria-live="polite" @if (in_array($analysisStatus, ['queued', 'running'], true)) wire:poll.2s="refreshReport" @endif>
            <p class="text-xs font-bold uppercase tracking-[0.12em] text-gray-500">Step 3 · Analyze your business</p>
            <h2 id="step-three-heading" class="mt-2 text-2xl font-bold tracking-tight text-gray-950 sm:text-3xl">{{ $report?->business_name ?? $placeName }}</h2>

            @if (in_array($analysisStatus, ['queued', 'running'], true))
                <p class="mt-2 text-base text-gray-700">Your analysis is running. I'll update this page as each real step completes.</p>

                <div class="mt-5 space-y-2">
                    @forelse ($progress['stages'] ?? [] as $stage)
                        @php($state = $stage['status'] ?? 'pending')
                        <div class="flex items-center gap-3 text-sm">
                            <span class="flex h-5 w-5 shrink-0 items-center justify-center" aria-hidden="true">
                                @if ($state === 'completed')
                                    <span class="text-emerald-600">✓</span>
                                @elseif ($state === 'active')
                                    <span class="h-3 w-3 animate-pulse rounded-full bg-primary-600"></span>
                                @elseif ($state === 'skipped')
                                    <span class="text-gray-400">—</span>
                                @else
                                    <span class="h-3 w-3 rounded-full border border-gray-300"></span>
                                @endif
                            </span>
                            <span @class(['text-gray-700' => $state === 'completed', 'font-semibold text-gray-950' => $state === 'active', 'text-gray-500' => in_array($state, ['pending', 'skipped'], true)])>
                                {{ $stage['label'] }}
                                @if ($state === 'skipped') <span class="text-xs text-gray-400">(not available)</span> @endif
                            </span>
                        </div>
                    @empty
                        <p class="text-sm text-gray-600">I've accepted your request and am preparing the audit.</p>
                    @endforelse
                </div>
            @elseif (in_array($analysisStatus, ['completed', 'completed_partial'], true))
                <div class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 p-5">
                    <h3 class="text-base font-bold text-emerald-900">Your growth report is ready.</h3>
                    <p class="mt-1 text-sm text-emerald-800">I've finished the analysis. Open the report to see the most important finding and your next step.</p>
                    <button type="button" wire:click="viewReport" class="mt-3 inline-flex min-h-12 items-center justify-center rounded-xl bg-primary-600 px-6 py-3 text-base font-bold text-white">View my growth report</button>
                </div>
            @elseif ($analysisStatus === 'failed')
                <div class="mt-4 rounded-xl border border-red-200 bg-red-50 p-5" role="alert">
                    <h3 class="text-base font-bold text-red-900">I couldn't complete this analysis.</h3>
                    <p class="mt-1 text-sm text-red-800">{{ $report?->error_message ?: 'The provider data was unavailable.' }}</p>
                    <button type="button" wire:click="startAnalysis" class="mt-3 inline-flex min-h-12 items-center justify-center rounded-xl bg-primary-600 px-5 py-3 text-base font-bold text-white">Try again</button>
                </div>
            @endif
        </section>
    @endif
</div>

@if ($placesEnabled)
    <script>
        (g => { var h, a, k, p = "The Google Maps JavaScript API", c = "google", l = "importLibrary", q = "__ib__", m = document, b = window; b = b[c] || (b[c] = {}); var d = b.maps || (b.maps = {}), r = new Set, e = new URLSearchParams, u = () => h || (h = new Promise(async (f, n) => { await (a = m.createElement("script")); e.set("libraries", [...r] + ""); for (k in g) e.set(k.replace(/[A-Z]/g, t => "_" + t[0].toLowerCase()), g[k]); e.set("callback", c + ".maps." + q); a.src = `https://maps.${c}apis.com/maps/api/js?` + e; d[q] = f; a.onerror = () => h = n(Error(p + " could not load.")); a.nonce = m.querySelector("script[nonce]")?.nonce || ""; m.head.append(a); })); d[l] ? console.warn(p + " only loads once. Ignoring:", g) : d[l] = (f, ...n) => r.add(f) && u().then(() => d[l](f, ...n)); })({
            key: "{{ $placesApiKey }}",
            v: "weekly",
        });

        window.freeAuditSearch = () => ({
            autocomplete: null,
            place: null,
            selectedName: '',
            selectedAddress: '',
            initError: '',

            async initAutocomplete() {
                const mapsReady = await (async () => {
                    for (let attempt = 0; attempt < 12; attempt += 1) {
                        if (window.google?.maps?.importLibrary) {
                            return true;
                        }
                        await new Promise((resolve) => setTimeout(resolve, 500));
                    }
                    return false;
                })();

                if (!mapsReady) {
                    this.initError = 'Business search is unavailable right now.';
                    return;
                }

                try {
                    const { Autocomplete } = await google.maps.importLibrary('places');
                    this.autocomplete = new Autocomplete(this.$refs.placeInput, {
                        fields: ['place_id', 'name', 'formatted_address', 'address_components'],
                    });
                    this.autocomplete.addListener('place_changed', () => {
                        const place = this.autocomplete.getPlace();
                        if (!place?.place_id) {
                            this.clearPlace();
                            return;
                        }
                        this.place = place;
                        this.selectedName = place.name || '';
                        this.selectedAddress = place.formatted_address || '';
                        const locality = (place.address_components || []).find(
                            (component) => component.types.includes('locality'),
                        )?.long_name;
                        const region = (place.address_components || []).find(
                            (component) => component.types.includes('administrative_area_level_1'),
                        )?.long_name;
                        this.$wire.set('placeId', place.place_id);
                        this.$wire.set('placeName', place.name || '');
                        this.$wire.set('placeAddress', place.formatted_address || '');
                        this.$wire.set('placeCity', locality || region || '');
                    });
                } catch (error) {
                    this.initError = 'Business search could not be loaded.';
                }
            },

            clearPlace() {
                this.place = null;
                this.selectedName = '';
                this.selectedAddress = '';
                this.$wire.set('placeId', '');
                this.$wire.set('placeName', '');
                this.$wire.set('placeAddress', '');
                this.$wire.set('placeCity', '');
                if (this.$refs.placeInput) {
                    this.$refs.placeInput.value = '';
                    this.$refs.placeInput.focus();
                }
            },
        });
    </script>
@endif
