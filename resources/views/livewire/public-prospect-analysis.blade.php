<main class="space-y-8" aria-labelledby="prospect-title">
    <header class="relative overflow-hidden rounded-[2rem] bg-slate-950 px-5 py-10 text-white shadow-2xl sm:px-10 sm:py-14">
        <div class="absolute -right-20 -top-24 h-72 w-72 rounded-full bg-primary-500/20 blur-3xl" aria-hidden="true"></div>
        <div class="relative grid gap-8 lg:grid-cols-[1.15fr_0.85fr] lg:items-center">
            <div>
                <p class="inline-flex rounded-full border border-white/15 bg-white/10 px-3 py-1 text-xs font-bold uppercase tracking-[0.2em] text-primary-200">Free evidence-backed review</p>
                <h1 id="prospect-title" class="mt-5 text-4xl font-black tracking-tight sm:text-5xl">See how your business shows up on Google.</h1>
                <p class="mt-5 max-w-2xl text-base leading-7 text-slate-300 sm:text-lg">I’ll review the exact public listing, compare genuinely relevant nearby businesses and show you the clearest opportunities. No login, card or Google access is needed to read the findings.</p>
            </div>
            <div class="rounded-2xl border border-white/10 bg-white/10 p-5 backdrop-blur-sm">
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-primary-200">What the review covers</p>
                <ul class="mt-4 space-y-3 text-sm text-slate-200">
                    <li class="flex gap-3"><span class="text-primary-300">01</span><span>Public category, rating, reviews and profile signals</span></li>
                    <li class="flex gap-3"><span class="text-primary-300">02</span><span>Up to three relevant nearby comparisons</span></li>
                    <li class="flex gap-3"><span class="text-primary-300">03</span><span>Three sampled customer searches, clearly scoped</span></li>
                    <li class="flex gap-3"><span class="text-primary-300">04</span><span>Priority improvements tied to exact evidence</span></li>
                </ul>
            </div>
        </div>
    </header>

    @if (! $publicEnabled)
        <section class="rounded-2xl border border-amber-300 bg-amber-50 p-6 text-amber-950" role="status">
            <h2 class="font-bold">Public reviews are temporarily unavailable</h2>
            <p class="mt-2 text-sm leading-6">New analyses are paused while access controls or the environment budget are being reviewed. Existing approved report links remain available.</p>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-xl shadow-slate-200/50 sm:p-8" aria-labelledby="search-heading">
        <h2 id="search-heading" class="greplio-section-title">Find the exact business</h2>
        <form wire:submit="search" class="mt-5 space-y-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="prospect-query" class="greplio-field-label">Business name</label>
                    <input id="prospect-query" wire:model="query" type="text" autocomplete="organization" maxlength="200" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-2 focus:ring-primary-200" placeholder="e.g. Harbor Dental">
                    @error('query') <p class="greplio-field-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="prospect-city" class="greplio-field-label">City</label>
                    <input id="prospect-city" wire:model="city" type="text" autocomplete="address-level2" maxlength="120" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-2 focus:ring-primary-200" placeholder="e.g. Chicago">
                    @error('city') <p class="greplio-field-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex items-center gap-3" aria-hidden="true">
                <span class="h-px grow bg-gray-200"></span>
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-500">or</span>
                <span class="h-px grow bg-gray-200"></span>
            </div>

            <div>
                <label for="prospect-maps-url" class="greplio-field-label">Full Google Maps listing link</label>
                <input id="prospect-maps-url" wire:model="mapsUrl" type="url" inputmode="url" maxlength="2000" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2 shadow-sm focus:border-primary-600 focus:outline-none focus:ring-2 focus:ring-primary-200" placeholder="https://www.google.com/maps/place/...">
                <p class="greplio-field-help">Only direct google.com Maps links are accepted. Shortened links and arbitrary URLs are not followed.</p>
                @error('mapsUrl') <p class="greplio-field-error">{{ $message }}</p> @enderror
            </div>

            @error('search') <p class="rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ $message }}</p> @enderror

            <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-primary-600 px-5 py-3 font-bold text-white shadow-sm hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700 disabled:opacity-60 sm:w-auto" wire:loading.attr="disabled" wire:target="search" @disabled(! $publicEnabled)>
                <span wire:loading.remove wire:target="search">Find my business</span>
                <span wire:loading wire:target="search">Searching…</span>
            </button>
        </form>
    </section>

    @if ($searchModel?->candidates)
        <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6" aria-labelledby="matches-heading">
            <h2 id="matches-heading" class="greplio-section-title">Select the exact business</h2>
            <p class="greplio-body mt-1">Selecting a public listing does not verify ownership. I use it only as the identity for this public report.</p>
            <div class="mt-4 space-y-3">
                @foreach ($searchModel->candidates as $candidate)
                    <button type="button" wire:key="candidate-{{ $candidate['key'] }}" wire:click="selectListing('{{ $candidate['key'] }}')" wire:loading.attr="disabled" wire:target="selectListing('{{ $candidate['key'] }}')" class="w-full rounded-xl border border-gray-200 p-4 text-left transition hover:border-primary-500 hover:bg-primary-50/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">
                        <span class="block font-bold text-gray-950">{{ $candidate['name'] }}</span>
                        @if ($candidate['address']) <span class="mt-1 block text-sm text-gray-700">{{ $candidate['address'] }}</span> @endif
                        <span class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-600">
                            @if ($candidate['category']) <span>{{ $candidate['category'] }}</span> @endif
                            @if ($candidate['rating'] !== null) <span>{{ number_format((float) $candidate['rating'], 1) }} rating</span> @endif
                            @if ($candidate['review_count'] !== null) <span>{{ number_format((int) $candidate['review_count']) }} public reviews</span> @endif
                        </span>
                    </button>
                @endforeach
            </div>
            @error('selection') <p class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">{{ $message }}</p> @enderror
        </section>
    @endif

    @if ($report)
        <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6" aria-live="polite" @if ($report->status === 'queued' || $report->status === 'running') wire:poll.3s="refreshReport" @endif>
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
</main>
