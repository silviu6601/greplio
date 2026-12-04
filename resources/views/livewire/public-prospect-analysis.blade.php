<div class="space-y-8">
    <x-section.hero class="w-full mb-8">
        <div class="mx-auto max-w-3xl px-4 py-10 text-center sm:py-16">
            <x-heading.h1 class="mt-4 text-primary-50 font-bold">Get your free Google Business Profile audit.</x-heading.h1>
            <p class="mx-auto mt-4 max-w-xl text-lg text-primary-50/90">Discover what you can improve to attract more local customers.</p>

            <div class="mx-auto mt-8 max-w-xl" x-data="freeAuditSearch()" x-init="initAutocomplete()">
                @if ($placesEnabled)
                    <label for="prospect-place" class="sr-only">Search for your business</label>
                    <div class="relative">
                        <div id="prospect-place" class="overflow-hidden rounded-xl bg-white shadow-lg" aria-describedby="prospect-place-help"></div>
                        <svg class="pointer-events-none absolute right-4 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                    </div>
                    <p id="prospect-place-help" class="mt-2 text-sm text-primary-50/80">Start typing your business name, then select the matching location.</p>
                @else
                    <p class="rounded-xl bg-white/10 p-4 text-sm text-primary-50">Business search is unavailable right now.</p>
                @endif

                <input type="hidden" wire:model="placeId">
                <input type="hidden" wire:model="placeName">
                <input type="hidden" wire:model="placeAddress">
                <input type="hidden" wire:model="placeCity">

                <template x-if="selectedName">
                    <div class="mt-4 rounded-xl border border-white/30 bg-white/10 p-4 text-left text-primary-50">
                        <p class="font-bold" x-text="selectedName"></p>
                        <p class="mt-1 text-sm text-primary-50/80" x-text="selectedAddress"></p>
                    </div>
                </template>

                <template x-if="initError">
                    <p class="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800" x-text="initError"></p>
                </template>

                @error('placeId') <p class="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800">{{ $message }}</p> @enderror
                @error('search') <p class="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800" role="alert">{{ $message }}</p> @enderror

                <button
                    type="button"
                    wire:click="search"
                    wire:loading.attr="disabled"
                    wire:target="search"
                    x-bind:disabled="!$wire.placeId"
                    class="mt-4 inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-white px-6 py-3 text-base font-bold text-primary-600 shadow-lg transition hover:bg-primary-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
                >
                    <span wire:loading.remove wire:target="search">Get my free audit</span>
                    <span wire:loading wire:target="search">Analyzing your business…</span>
                </button>

                <div class="mt-6 flex items-center justify-center gap-3 text-sm text-primary-50/80">
                    <span class="h-px w-12 bg-white/30" aria-hidden="true"></span>
                    <span>or</span>
                    <span class="h-px w-12 bg-white/30" aria-hidden="true"></span>
                </div>

                <form method="POST" action="{{ route('free-audit.google.connect') }}" class="mt-4">
                    @csrf
                    <button
                        type="submit"
                        class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl border border-white bg-transparent px-6 py-3 text-base font-bold text-white transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white sm:w-auto"
                    >
                        Connect Google Business Profile
                    </button>
                </form>
            </div>
        </div>
    </x-section.hero>

    @if ($searchModel?->candidates)
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6" aria-labelledby="matches-heading">
            <h2 id="matches-heading" class="greplio-section-title">Confirm this business</h2>
            <p class="greplio-body mt-1">Selecting a public listing does not verify ownership. I use it only as the identity for this public report.</p>
            <div class="mt-4 space-y-3">
                @foreach ($searchModel->candidates as $candidate)
                    <button type="button" wire:key="candidate-{{ $candidate['key'] }}" wire:click="selectListing('{{ $candidate['key'] }}')" wire:loading.attr="disabled" wire:target="selectListing('{{ $candidate['key'] }}')" class="w-full rounded-xl border border-gray-200 p-4 text-left transition hover:border-primary-500 hover:bg-primary-50/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">
                        <span class="block font-bold text-gray-950">{{ $candidate['name'] }}</span>
                        @if ($candidate['address']) <span class="mt-1 block text-sm text-gray-700">{{ $candidate['address'] }}</span> @endif
                        <span class="mt-3 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-bold text-white">Generate my audit</span>
                    </button>
                @endforeach
            </div>
            @error('selection') <p class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ $message }}</p> @enderror
        </section>
    @endif

    @if ($report)
        <section class="mx-auto max-w-5xl rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6" aria-live="polite" @if ($report->status === 'queued' || $report->status === 'running') wire:poll.3s="refreshReport" @endif>
            @if ($report->status === 'queued' || $report->status === 'running')
                <h2 class="greplio-section-title">I’m reviewing {{ $report->business_name }}.</h2>
                <p class="greplio-body mt-2">I’m checking the selected public listing, nearby comparators and sampled Maps visibility. This can take a moment.</p>
            @elseif (in_array($report->status, ['completed', 'completed_partial'], true))
                @php(app(\App\Services\Prospects\ProspectReportAccessService::class)->recordView($report, request(), 'inline_report_viewed'))
                <x-prospects.report-content :report="$report" :token="null" :inline="true" :contact-saved="$contactSaved" />
                @if ($shareUrl)
                    <div class="mt-6 flex flex-col gap-3 border-t border-gray-200 pt-5 sm:flex-row">
                        <a href="{{ $shareUrl }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">Open shareable report</a>
                        <a href="{{ route('prospect-reports.pdf', ['token' => basename($shareUrl)]) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 px-5 py-3 font-bold text-gray-900 hover:bg-gray-50">Download PDF</a>
                    </div>
                @endif
            @else
                <h2 class="greplio-section-title">I couldn’t complete this public review.</h2>
                <p class="mt-2 text-sm text-red-800" role="alert">{{ $report->error_message ?: 'The provider data was unavailable.' }}</p>
            @endif
        </section>
    @endif
</div>

@if ($placesEnabled)
    <style>
        #prospect-place gmp-place-autocomplete {
            display: block;
            width: 100%;
        }
        #prospect-place gmp-place-autocomplete input {
            width: 100%;
            min-height: 3rem;
            padding: 0.75rem 3rem 0.75rem 1rem;
            font-size: 1rem;
            color: #111827;
        }
    </style>
    <script>
        (g => { var h, a, k, p = "The Google Maps JavaScript API", c = "google", l = "importLibrary", q = "__ib__", m = document, b = window; b = b[c] || (b[c] = {}); var d = b.maps || (b.maps = {}), r = new Set, e = new URLSearchParams, u = () => h || (h = new Promise(async (f, n) => { await (a = m.createElement("script")); e.set("libraries", [...r] + ""); for (k in g) e.set(k.replace(/[A-Z]/g, t => "_" + t[0].toLowerCase()), g[k]); e.set("callback", c + ".maps." + q); a.src = `https://maps.${c}apis.com/maps/api/js?` + e; d[q] = f; a.onerror = () => h = n(Error(p + " could not load.")); a.nonce = m.querySelector("script[nonce]")?.nonce || ""; m.head.append(a); })); d[l] ? console.warn(p + " only loads once. Ignoring:", g) : d[l] = (f, ...n) => r.add(f) && u().then(() => d[l](f, ...n)); })({
            key: "{{ $placesApiKey }}",
            v: "weekly",
        });

        window.freeAuditSearch = () => ({
            autocomplete: null,
            selectedName: '',
            selectedAddress: '',
            initError: '',

            async initAutocomplete() {
                if (!window.google?.maps?.importLibrary) {
                    this.initError = 'Business search is unavailable right now.';
                    return;
                }

                try {
                    const { PlaceAutocompleteElement } = await google.maps.importLibrary('places');
                    const autocomplete = new PlaceAutocompleteElement();
                    autocomplete.id = 'prospect-place-autocomplete';
                    autocomplete.placeholder = 'Search for your business by name or address';
                    document.getElementById('prospect-place').appendChild(autocomplete);
                    this.autocomplete = autocomplete;

                    autocomplete.addEventListener('gmp-select', async ({ placePrediction }) => {
                        if (!placePrediction) {
                            this.clearPlace();
                            return;
                        }

                        const place = placePrediction.toPlace();
                        await place.fetchFields({
                            fields: ['id', 'displayName', 'formattedAddress', 'addressComponents'],
                        });

                        if (!place.id) {
                            this.clearPlace();
                            return;
                        }

                        const components = place.addressComponents || [];
                        const locality = components.find(
                            (component) => (component.types || []).includes('locality'),
                        )?.longText;
                        const region = components.find(
                            (component) => (component.types || []).includes('administrative_area_level_1'),
                        )?.longText;
                        this.selectedName = place.displayName || '';
                        this.selectedAddress = place.formattedAddress || '';
                        this.$wire.set('placeId', place.id);
                        this.$wire.set('placeName', place.displayName || '');
                        this.$wire.set('placeAddress', place.formattedAddress || '');
                        this.$wire.set('placeCity', locality || region || '');
                    });
                } catch (error) {
                    this.initError = 'Business search could not be loaded.';
                }
            },

            clearPlace() {
                this.selectedName = '';
                this.selectedAddress = '';
                this.$wire.set('placeId', '');
                this.$wire.set('placeName', '');
                this.$wire.set('placeAddress', '');
                this.$wire.set('placeCity', '');
            },
        });
    </script>
@endif
