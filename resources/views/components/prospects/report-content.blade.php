@props(['report', 'token' => null, 'inline' => false, 'contactSaved' => false])

<article class="space-y-8">
    <header class="rounded-2xl bg-slate-950 p-5 text-white sm:p-8">
        <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-primary-300">{{ $report->audit_mode === 'connected' ? 'Greplio connected growth audit' : 'Greplio public growth audit' }}</p>
                <h2 class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">{{ $report->business_name }}</h2>
                <p class="mt-2 text-sm leading-6 text-slate-300">{{ $report->address }}</p>
                <p class="mt-3 text-xs text-slate-400">Observed {{ $report->observed_at?->format('j F Y, H:i T') }} · {{ $report->audit_mode === 'connected' ? 'Authorized Google data' : 'Public data only' }}</p>
            </div>
            <div class="grid grid-cols-2 gap-2 sm:min-w-56">
                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><span class="block text-xs text-slate-400">Rating</span><strong class="mt-1 block text-2xl">{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</strong></div>
                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><span class="block text-xs text-slate-400">Reviews</span><strong class="mt-1 block text-2xl">{{ data_get($report->business_snapshot, 'review_count') !== null ? number_format((int) data_get($report->business_snapshot, 'review_count')) : '—' }}</strong></div>
            </div>
        </div>
    </header>

    <section class="rounded-2xl border border-primary-200 bg-primary-50 p-5 text-primary-950 sm:p-6" aria-labelledby="report-summary-heading">
        <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary-700">Executive summary</p>
        <h3 id="report-summary-heading" class="mt-2 text-xl font-black">What I found</h3>
        <p class="mt-3 text-base leading-7">{{ $report->summary }}</p>
    </section>

    @php($readiness = app(\App\Services\Prospects\ProfileReadinessScore::class)->compute($report))
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="readiness-heading">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 id="readiness-heading" class="text-xl font-black">Profile readiness</h3>
                <p class="mt-1 text-sm leading-6 text-gray-700">{{ $readiness['explanation'] }}</p>
            </div>
            @if ($readiness['score'] !== null)
                <div class="text-center">
                    <div class="text-4xl font-black text-primary-700">{{ $readiness['score'] }}<span class="text-lg text-gray-400">/100</span></div>
                    <div class="mt-1 text-xs font-bold uppercase tracking-wide text-gray-500">{{ $readiness['label'] }}</div>
                </div>
            @else
                <div class="rounded-lg bg-slate-100 px-4 py-3 text-sm font-semibold text-gray-700">Not enough evidence</div>
            @endif
        </div>

        <div class="mt-5 grid gap-3 sm:grid-cols-2">
            @foreach ($readiness['components'] as $component)
                @php($width = $component['score'] === null ? 0 : max(0, min(100, (int) $component['score'])))
                <div class="rounded-xl border border-slate-200 p-3">
                    <div class="flex items-center justify-between gap-3">
                        <span class="font-bold text-gray-950">{{ $component['label'] }}</span>
                        <span class="text-sm font-semibold text-gray-500">{{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</span>
                    </div>
                    <div class="mt-2 h-2 rounded-full bg-slate-100">
                        <div class="h-2 rounded-full bg-primary-600" style="width: {{ $width }}%"></div>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-gray-600">{{ $component['explanation'] }}</p>
                </div>
            @endforeach
        </div>

        <p class="mt-4 text-xs text-gray-500">{{ $readiness['disclaimer'] }}</p>
    </section>

    @if ($report->strengths)
        <section aria-labelledby="strengths-heading">
            <h3 id="strengths-heading" class="text-xl font-black">What's already working</h3>
            <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                @foreach ($report->strengths as $strength)
                    <li class="flex gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm leading-6 text-emerald-950"><span aria-hidden="true" class="font-bold">✓</span><span>{{ $strength }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section aria-labelledby="opportunities-heading">
        <h3 id="opportunities-heading" class="text-xl font-black">The most valuable opportunities</h3>
        @forelse ($report->opportunities ?? [] as $opportunity)
            <article class="mt-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-black uppercase tracking-[0.16em] text-primary-700">Priority {{ $loop->iteration }}</span>
                    @if ($opportunity['requires_confirmation'] ?? false)
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">Needs your input</span>
                    @else
                        <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-800">I can prepare this</span>
                    @endif
                </div>
                <h4 class="mt-2 text-lg font-black text-gray-950">{{ $opportunity['title'] }}</h4>
                <p class="mt-2 text-sm leading-6 text-gray-700"><strong>What I found:</strong> {{ $opportunity['observed'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>Why it matters:</strong> {{ $opportunity['why_it_matters'] }}</p>
                @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
                    <p class="mt-1 text-sm leading-6 text-gray-700"><strong>What I prepared:</strong> {{ $opportunity['improvement'] }}</p>
                @endif
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>How Greplio helps:</strong> {{ $opportunity['greplio_can_help'] ?? 'I can prepare and manage this with your approval.' }}</p>
            </article>
        @empty
            <p class="mt-2 text-sm text-gray-600">I did not find a substantial immediate weakness in the information I could verify, and I won't invent one.</p>
        @endforelse
    </section>

    @if (data_get($report->search_visibility, 'queries'))
        <section aria-labelledby="demand-heading">
            <h3 id="demand-heading" class="text-xl font-black">What nearby customers search for</h3>
            <p class="mt-1 text-sm text-gray-600">These are sampled Google Maps positions for the exact searches below, not a universal ranking.</p>
            <ul class="mt-3 space-y-2">
                @foreach (data_get($report->search_visibility, 'queries') as $query)
                    <li class="rounded-xl border border-slate-200 p-3 text-sm">
                        <strong>{{ $query['query'] }}</strong>
                        <span class="ml-2 text-gray-600">
                            {{ $query['status'] === 'provider_failure' ? 'Not available right now.' : ($query['position'] ? 'Shown at sampled position '.$query['position'].'.' : 'Not observed in the sampled results.') }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @php($heatmap = data_get($report->search_visibility, 'heatmap'))
    @if (filled(data_get($heatmap, 'points')))
        <section aria-labelledby="heatmap-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 id="heatmap-heading" class="text-xl font-black">Where your business is visible nearby</h3>
            <p class="mt-1 text-sm text-gray-600">A bounded scan of "{{ data_get($heatmap, 'keyword') }}" around the business location. Dots show where the listing was observed in sampled Maps results on {{ \Illuminate\Support\Str::of(data_get($heatmap, 'observed_at'))->limit(10, '') }}.</p>
            @php($points = collect(data_get($heatmap, 'points', []))->filter(fn ($p) => is_numeric(data_get($p, 'lat')) && is_numeric(data_get($p, 'lng'))))
            @if ($points->isNotEmpty())
                @php($latMin = (float) $points->min('lat'))
                @php($latMax = (float) $points->max('lat'))
                @php($lngMin = (float) $points->min('lng'))
                @php($lngMax = (float) $points->max('lng'))
                @php($latSpan = max(0.0001, $latMax - $latMin))
                @php($lngSpan = max(0.0001, $lngMax - $lngMin))
                <svg viewBox="0 0 320 180" role="img" aria-label="Geographic visibility heatmap" class="mt-4 h-auto w-full rounded-lg border border-slate-200">
                    @foreach ($points as $point)
                        @php($x = 20 + (($point['lng'] - $lngMin) / $lngSpan) * 280)
                        @php($y = 150 - (($point['lat'] - $latMin) / $latSpan) * 120)
                        @php($position = data_get($point, 'position'))
                        @php($color = ($point['status'] ?? null) === 'provider_failure' ? '#ef4444' : ($position !== null && $position <= 3 ? '#059669' : ($position !== null && $position <= 10 ? '#d97706' : '#9ca3af')))
                        <circle cx="{{ round($x, 1) }}" cy="{{ round($y, 1) }}" r="7" fill="{{ $color }}" stroke="#fff" stroke-width="1.5">
                            <title>{{ 'lat '.$point['lat'].', lng '.$point['lng'].' — '.($position !== null ? 'position '.$position : 'not observed') }}</title>
                        </circle>
                    @endforeach
                </svg>
                <p class="mt-2 text-xs text-gray-500">Green = shown in the top 3 · Amber = shown in the top 10 · Grey = not observed in the sampled depth · Red = unavailable for that point. This is a snapshot, not a guarantee of future visibility.</p>
            @endif
        </section>
    @endif

    @if (data_get($report->search_demand, 'keywords'))
        <section aria-labelledby="search-demand-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 id="search-demand-heading" class="text-xl font-black">What customers search for online</h3>
            <p class="mt-1 text-sm text-gray-600">Country-level Google keyword estimates for {{ data_get($report->search_demand, 'country') ?? 'the business market' }}. These are search-volume estimates, not Google Business Profile impressions or guaranteed customers.</p>
            @php($maxVolume = max(1, (int) collect(data_get($report->search_demand, 'keywords'))->max('search_volume')))
            <ul class="mt-4 space-y-3">
                @foreach (collect(data_get($report->search_demand, 'keywords'))->sortByDesc('search_volume')->take(8) as $keyword)
                    <li class="text-sm">
                        <div class="flex items-center justify-between gap-3">
                            <span class="font-semibold text-gray-900">{{ $keyword['keyword'] }}</span>
                            <span class="text-gray-600">{{ is_numeric($keyword['search_volume']) ? number_format((int) $keyword['search_volume']).' monthly searches' : 'No volume estimate' }}</span>
                        </div>
                        <div class="mt-1 h-2 rounded-full bg-slate-100">
                            <div class="h-2 rounded-full bg-primary-600" style="width: {{ is_numeric($keyword['search_volume']) ? max(0, min(100, (int) round(((int) $keyword['search_volume'] / $maxVolume) * 100))) : 0 }}%"></div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if (data_get($report->search_demand, 'limitations'))
                <p class="mt-3 text-xs text-gray-500">{{ implode(' ', data_get($report->search_demand, 'limitations')) }}</p>
            @endif
        </section>
    @elseif (data_get($report->search_demand, 'status'))
        <section aria-labelledby="search-demand-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 id="search-demand-heading" class="text-xl font-black">What customers search for online</h3>
            <p class="mt-2 text-sm text-gray-600">{{ implode(' ', data_get($report->search_demand, 'limitations', ['Search-demand estimates were not available for this report.'])) }}</p>
        </section>
    @endif

    @if (data_get($report->competitor_comparison, 'competitors'))
        <section aria-labelledby="comparison-heading">
            <h3 id="comparison-heading" class="text-xl font-black">How you compare nearby</h3>
            <p class="mt-1 text-sm text-gray-600">Selected from the sampled Maps results by category and market overlap, not by review count alone.</p>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead><tr class="border-b border-gray-200"><th class="p-2">Business</th><th class="p-2">Rating</th><th class="p-2">Reviews</th><th class="p-2">Best sampled position</th></tr></thead>
                    <tbody>
                        <tr class="border-b border-primary-100 bg-primary-50"><th class="p-3">{{ $report->business_name }}</th><td class="p-3">{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</td><td class="p-3">{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</td><td class="p-3">Your listing</td></tr>
                        @foreach (data_get($report->competitor_comparison, 'competitors', []) as $competitor)
                            <tr class="border-b border-gray-100"><th class="p-3 font-medium">{{ $competitor['name'] }}</th><td class="p-3">{{ $competitor['rating'] ?? '—' }}</td><td class="p-3">{{ $competitor['review_count'] ?? '—' }}</td><td class="p-3">{{ $competitor['sampled_best_position'] ?? '—' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <div>
                    <h4 class="text-sm font-bold text-gray-900">Rating</h4>
                    @php($yourRating = is_numeric(data_get($report->business_snapshot, 'rating')) ? (float) data_get($report->business_snapshot, 'rating') : null)
                    @foreach (array_merge([['name' => $report->business_name, 'rating' => $yourRating]], collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => ['name' => $c['name'], 'rating' => is_numeric($c['rating'] ?? null) ? (float) $c['rating'] : null])->all()) as $ratingRow)
                        <div class="mt-2">
                            <div class="flex justify-between text-xs text-gray-700"><span>{{ $ratingRow['name'] }}</span><span>{{ $ratingRow['rating'] === null ? '—' : number_format($ratingRow['rating'], 1) }}</span></div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-primary-600" style="width: {{ $ratingRow['rating'] === null ? 0 : min(100, (int) round(($ratingRow['rating'] / 5) * 100)) }}%"></div></div>
                        </div>
                    @endforeach
                </div>
                <div>
                    <h4 class="text-sm font-bold text-gray-900">Review volume</h4>
                    @php($maxReviews = max(1, (int) data_get($report->business_snapshot, 'review_count'), ...collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => (int) ($c['review_count'] ?? 0))->all()))
                    @foreach (array_merge([['name' => $report->business_name, 'reviews' => (int) data_get($report->business_snapshot, 'review_count')]], collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => ['name' => $c['name'], 'reviews' => (int) ($c['review_count'] ?? 0)])->all()) as $reviewRow)
                        <div class="mt-2">
                            <div class="flex justify-between text-xs text-gray-700"><span>{{ $reviewRow['name'] }}</span><span>{{ $reviewRow['reviews'] > 0 ? number_format($reviewRow['reviews']) : '—' }}</span></div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-primary-600" style="width: {{ $reviewRow['reviews'] > 0 ? min(100, (int) round(($reviewRow['reviews'] / $maxReviews) * 100)) : 0 }}%"></div></div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section x-data="{
        visits: 500,
        enquiryPct: 5,
        conversionPct: 25,
        value: 80,
        clamp(n, min, max) { return Math.min(max, Math.max(min, Number(n) || 0)); },
        get safeVisits() { return this.clamp(this.visits, 0, 100000); },
        get safeEnquiry() { return this.clamp(this.enquiryPct, 0, 100); },
        get safeConversion() { return this.clamp(this.conversionPct, 0, 100); },
        get safeValue() { return this.clamp(this.value, 0, 1000000); },
        get enquiries() { return Math.round(this.safeVisits * (this.safeEnquiry / 100)); },
        get customers() { return Math.round(this.enquiries * (this.safeConversion / 100)); },
        get revenue() { return Math.round(this.customers * this.safeValue); },
        fmt(n) { return '$' + new Intl.NumberFormat('en-US').format(n); }
    }" aria-labelledby="calculator-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 id="calculator-heading" class="text-xl font-black">Explore the possible upside</h3>
        <p class="mt-1 text-sm text-gray-600">This is an illustrative scenario, not a forecast. Adjust the assumptions to see a hypothetical outcome compared with the $99/month service.</p>
        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            <label class="block text-sm"><span class="font-semibold">Additional profile visits / month</span><input type="number" min="0" max="100000" step="1" inputmode="numeric" x-model="visits" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
            <label class="block text-sm"><span class="font-semibold">Enquiry rate (%)</span><input type="number" min="0" max="100" step="1" inputmode="numeric" x-model="enquiryPct" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
            <label class="block text-sm"><span class="font-semibold">Customer conversion rate (%)</span><input type="number" min="0" max="100" step="1" inputmode="numeric" x-model="conversionPct" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
            <label class="block text-sm"><span class="font-semibold">Average customer value (USD)</span><input type="number" min="0" max="1000000" step="1" inputmode="numeric" x-model="value" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
        </div>
        <div class="mt-4 rounded-xl bg-primary-50 p-4 text-sm text-primary-950">
            <p>In this scenario you could gain about <strong x-text="fmt(enquiries)">$0</strong> in enquiries and <strong x-text="fmt(revenue)">$0</strong> in revenue, compared with the <strong>$99/month</strong> Greplio service.</p>
        </div>
        <p class="mt-2 text-xs text-gray-500">Every value is an editable assumption. Greplio does not guarantee additional visits, customers or revenue; actual performance depends on the market and the changes Greplio manages with your approval.</p>
    </section>

    <section aria-labelledby="plan-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 id="plan-heading" class="text-xl font-black">Your first 30 days with Greplio</h3>
        @if (data_get($report, 'management_plan'))
            <ol class="mt-4 space-y-4">
                @foreach ($report->management_plan as $week)
                    <li class="rounded-xl border border-slate-100 p-3">
                        <div class="flex items-center gap-2">
                            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-primary-600 text-xs font-bold text-white">{{ $week['week'] }}</span>
                            <h4 class="text-sm font-black text-gray-950">{{ $week['title'] }}</h4>
                        </div>
                        <p class="mt-2 text-sm leading-6 text-gray-700">{{ $week['detail'] }}</p>
                        @if (filled($week['benefit'] ?? null))
                            <p class="mt-1 text-sm leading-6 text-gray-600"><strong>Why it matters:</strong> {{ $week['benefit'] }}</p>
                        @endif
                        @if (filled($week['requires'] ?? null))
                            <p class="mt-1 text-sm leading-6 text-gray-600"><strong>What you need to do:</strong> {{ $week['requires'] }}</p>
                        @endif
                        <p class="mt-1 text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $week['owner'] }}</p>
                    </li>
                @endforeach
            </ol>
        @else
            <ol class="mt-4 list-decimal space-y-2 pl-5 text-sm text-gray-700">
                <li>I verify the key business facts and prepare the exact description, services and contact details that are missing or unclear.</li>
                <li>You approve only what needs your input, and I keep a read-only watch on everything else.</li>
                <li>I monitor local visibility and reputation signals, then report what changed and what to work on next.</li>
                <li>You get a clear monthly report and can approve or pause my work at any time.</li>
            </ol>
        @endif
        <p class="mt-3 text-sm text-gray-600">Greplio is a done-for-you Google Business Profile manager at $99/month per location. I prepare the work and only make a change after you approve it.</p>
    </section>

    <details class="rounded-xl border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-bold">Expandable technical details</summary>
        @if ($report->section_analysis)
            <div class="mt-4 space-y-2">
                @foreach ($report->section_analysis as $section)
                    <div class="rounded-lg border border-slate-100 p-3 text-sm">
                        <p class="font-semibold">{{ $section['section'] }}</p>
                        <p class="text-gray-600">{{ $section['assessed'] }} checked · {{ $section['observed'] }} observed · {{ $section['unknown'] }} unknown · {{ $section['needs_confirmation'] }} need confirmation</p>
                    </div>
                @endforeach
            </div>
        @endif
        @if ($report->audit_mode === 'connected' && data_get($report->source_comparison, 'sources'))
            <div class="mt-4 space-y-2">
                @foreach (data_get($report->source_comparison, 'sources', []) as $source)
                    <p class="text-sm text-gray-700"><strong>{{ $source['name'] }}</strong> — {{ $source['provider'] }} · {{ str_replace('_', ' ', $source['status']) }}</p>
                @endforeach
            </div>
        @endif
        @if ($report->limitations)
            <ul class="mt-4 list-disc space-y-1 pl-5 text-sm text-gray-600">
                @foreach ($report->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach
            </ul>
        @endif
    </details>

    @if ($report->audit_mode !== 'connected')
        <section class="rounded-xl border border-primary-200 bg-primary-50 p-5" aria-labelledby="cta-heading">
            <h3 id="cta-heading" class="text-xl font-black">Have Greplio manage the improvements</h3>
            <p class="mt-2 text-sm text-gray-700">After you connect Google, I verify the exact business, retrieve the authorized profile and ask before any public change. Greplio is $99 per location per month.</p>
            <form method="POST" action="{{ $token ? route('prospect-reports.convert', ['token' => $token]) : '#' }}" class="mt-4">
                @csrf
                <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700" @disabled(! $token)>Connect Google</button>
            </form>
        </section>
    @endif

    @if ($inline)
        <section class="border-t border-gray-200 pt-5" aria-labelledby="contact-heading">
            <h3 id="contact-heading" class="text-xl font-black">Get this report by email</h3>
            <p class="mt-1 text-sm text-gray-600">Optional. You can keep using the report without sharing contact details.</p>
            @if ($contactSaved)
                <p class="mt-2 text-sm font-semibold text-emerald-700">Thank you. I've saved that email for this report only.</p>
            @else
                <form wire:submit="saveContact" class="mt-4 space-y-3">
                    <label for="prospect-email" class="block text-sm font-semibold">Email</label>
                    <input id="prospect-email" wire:model="email" type="email" autocomplete="email" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                    @error('email') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    <label class="flex items-start gap-3 text-sm"><input wire:model="contactConsent" type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-primary-600"> <span>I agree that Greplio may use this email to follow up about this report.</span></label>
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-5 py-3 font-bold text-gray-900 hover:bg-gray-50">{{ $contactSaved ? 'Saved' : 'Save email' }}</button>
                </form>
            @endif
        </section>
    @endif
</article>
