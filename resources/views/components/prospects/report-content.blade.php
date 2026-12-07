@props(['report', 'token' => null, 'inline' => false, 'contactSaved' => false])

<article class="space-y-8">
    <header class="rounded-2xl bg-slate-950 p-5 text-white sm:p-8">
        <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-primary-300">{{ $report->audit_mode === 'connected' ? 'Greplio connected profile review' : 'Greplio public profile review' }}</p>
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
            <h3 id="strengths-heading" class="greplio-section-title">What’s already working</h3>
            <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                @foreach ($report->strengths as $strength)
                    <li class="flex gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm leading-6 text-emerald-950"><span aria-hidden="true" class="font-bold">✓</span><span>{{ $strength }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section aria-labelledby="opportunities-heading">
        <h3 id="opportunities-heading" class="text-xl font-black">The most useful next steps</h3>
        @forelse ($report->opportunities ?? [] as $opportunity)
            <article class="mt-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <span class="text-xs font-black uppercase tracking-[0.16em] text-primary-700">Priority {{ $loop->iteration }}</span>
                <h4 class="mt-2 text-lg font-black text-gray-950">{{ $opportunity['title'] }}</h4>
                <p class="mt-2 text-sm leading-6 text-gray-700"><strong>Observed:</strong> {{ $opportunity['observed'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>Comparison:</strong> {{ $opportunity['comparison'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>Why it matters:</strong> {{ $opportunity['why_it_matters'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>What to improve:</strong> {{ $opportunity['improvement'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>How I can help:</strong> {{ $opportunity['greplio_can_help'] }}</p>
                @if (filled($opportunity['confidence'] ?? null) || filled($opportunity['impact_category'] ?? null))
                    <p class="mt-2 text-xs font-semibold text-slate-500">
                        @if (filled($opportunity['confidence'] ?? null)) Evidence confidence: {{ $opportunity['confidence'] }}. @endif
                        @if (filled($opportunity['impact_category'] ?? null)) Benefit: {{ str_replace('_', ' ', $opportunity['impact_category']) }}. @endif
                    </p>
                @endif
                @if ($opportunity['requires_confirmation'] ?? false)
                    <p class="mt-2 text-xs font-semibold text-amber-800">This requires owner confirmation or authorized access.</p>
                @endif
            </article>
        @empty
            <p class="greplio-body mt-2">I did not find a substantial immediate weakness in the public information I could verify. I won’t invent one to create a sales opportunity.</p>
        @endforelse
    </section>

    @if (data_get($report->competitor_comparison, 'competitors'))
        <section aria-labelledby="comparison-heading">
            @php($maxReviews = max(1, collect(data_get($report->competitor_comparison, 'competitors', []))->pluck('review_count')->filter()->push(data_get($report->business_snapshot, 'review_count'))->max() ?? 1))
            <h3 id="comparison-heading" class="text-xl font-black">Nearby comparison</h3>
            <p class="greplio-body mt-1">These businesses were selected from the sampled Maps results by category and market overlap, not by review count alone.</p>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead><tr class="border-b border-gray-200"><th class="p-2">Business</th><th class="p-2">Category</th><th class="p-2">Rating</th><th class="p-2">Reviews</th><th class="p-2">Best sampled position</th></tr></thead>
                    <tbody>
                        <tr class="border-b border-primary-100 bg-primary-50"><th class="p-3">{{ $report->business_name }}</th><td class="p-3">{{ $report->category ?: 'Not observed' }}</td><td class="p-3">{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</td><td class="p-3"><div class="flex items-center gap-2"><span>{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</span><span class="h-2 w-16 rounded-full bg-primary-100"><span class="block h-2 rounded-full bg-primary-600" style="width: {{ min(100, ((int) (data_get($report->business_snapshot, 'review_count') ?? 0) / $maxReviews) * 100) }}%"></span></span></div></td><td class="p-3">Your listing</td></tr>
                        @foreach (data_get($report->competitor_comparison, 'competitors', []) as $competitor)
                            <tr class="border-b border-gray-100"><th class="p-3 font-medium">{{ $competitor['name'] }}</th><td class="p-3">{{ $competitor['category'] ?: 'Not observed' }}</td><td class="p-3">{{ $competitor['rating'] ?? '—' }}</td><td class="p-3"><div class="flex items-center gap-2"><span>{{ $competitor['review_count'] ?? '—' }}</span><span class="h-2 w-16 rounded-full bg-slate-100"><span class="block h-2 rounded-full bg-slate-500" style="width: {{ min(100, ((int) ($competitor['review_count'] ?? 0) / $maxReviews) * 100) }}%"></span></span></div></td><td class="p-3">{{ $competitor['sampled_best_position'] ?? '—' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if (data_get($report->search_visibility, 'queries'))
        <section aria-labelledby="visibility-heading">
            <h3 id="visibility-heading" class="greplio-section-title">Sampled Google Maps visibility</h3>
            <p class="greplio-body mt-1">These are sampled positions for the exact queries below, not a universal ranking.</p>
            <ul class="mt-3 space-y-2">
                @foreach (data_get($report->search_visibility, 'queries') as $query)
                    <li class="rounded-xl border border-slate-200 p-3 text-sm"><strong>{{ $query['query'] }}</strong><span class="ml-2 text-slate-600">{{ $query['status'] === 'provider_failure' ? 'provider result unavailable — not treated as a ranking observation' : ($query['position'] ? 'shown at sampled position '.$query['position'] : 'not observed within the sampled depth') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($report->business_snapshot)
        <section aria-labelledby="profile-overview-heading">
            <h3 id="profile-overview-heading" class="text-xl font-black">Business overview</h3>
            <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Category</dt><dd class="mt-2 font-bold">{{ data_get($report->business_snapshot, 'category', 'Not observed') ?: 'Not observed' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Rating</dt><dd class="mt-2 font-bold">{{ data_get($report->business_snapshot, 'rating') ?? 'Not observed' }}</dd><div class="mt-2 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-amber-400" style="width: {{ min(100, max(0, ((float) (data_get($report->business_snapshot, 'rating') ?? 0) / 5) * 100)) }}%"></div></div></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Reviews</dt><dd class="mt-2 font-bold">{{ data_get($report->business_snapshot, 'review_count') !== null ? number_format((int) data_get($report->business_snapshot, 'review_count')) : 'Not observed' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Website</dt><dd class="mt-2 font-bold">{{ data_get($report->business_snapshot, 'website') ? 'Observed' : 'Not observed' }}</dd></div>
            </dl>
        </section>
    @endif

    @if ($report->audit_mode === 'connected' && data_get($report->profile_snapshot, 'business_name'))
        <section aria-labelledby="authorized-profile-heading">
            <h3 id="authorized-profile-heading" class="text-xl font-black">Authorized profile data</h3>
            <p class="greplio-body mt-1">Collected from your connected Google Business Profile. This is the original information, shown separately from my interpretation.</p>
            <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Business</dt><dd class="mt-2 font-bold">{{ data_get($report->profile_snapshot, 'business_name', 'Not set') ?: 'Not set' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Category</dt><dd class="mt-2 font-bold">{{ data_get($report->profile_snapshot, 'primary_category.displayName', data_get($report->profile_snapshot, 'primary_category.name', 'Not set')) ?: 'Not set' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Description</dt><dd class="mt-2 font-bold">{{ data_get($report->profile_snapshot, 'description') ? 'Set' : 'Not set' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Website</dt><dd class="mt-2 font-bold">{{ data_get($report->profile_snapshot, 'website', 'Not set') ?: 'Not set' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Phone</dt><dd class="mt-2 font-bold">{{ data_get($report->profile_snapshot, 'primary_phone', 'Not set') ?: 'Not set' }}</dd></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><dt class="text-xs font-bold uppercase tracking-wide text-slate-500">Photos</dt><dd class="mt-2 font-bold">{{ data_get($report->profile_snapshot, 'media_count') !== null ? number_format((int) data_get($report->profile_snapshot, 'media_count')) : 'Not observed' }}</dd></div>
            </dl>
        </section>
    @endif

    @if ($report->audit_mode === 'connected' && filled($report->google_search_keywords))
        <section aria-labelledby="search-keywords-heading">
            <h3 id="search-keywords-heading" class="text-xl font-black">Google search keywords</h3>
            <p class="greplio-body mt-1">Actual authorized Google Business Profile search-keyword impressions for the most recent month. “No value” means Google returned no impressions, not zero.</p>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead><tr class="border-b border-gray-200"><th class="p-2">Keyword</th><th class="p-2">Impressions</th><th class="p-2">Threshold</th></tr></thead>
                    <tbody>
                        @foreach ($report->google_search_keywords as $keyword)
                            <tr class="border-b border-gray-100"><td class="p-3">{{ $keyword['searchKeyword'] ?? $keyword['keyword'] ?? '—' }}</td><td class="p-3">{{ $keyword['value'] ?? 'No value' }}</td><td class="p-3">{{ $keyword['threshold'] ?? '—' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($report->section_analysis)
        <section aria-labelledby="section-analysis-heading">
            <h3 id="section-analysis-heading" class="text-xl font-black">Expandable audit coverage</h3>
            <p class="greplio-body mt-1">This shows what was assessed in the {{ $report->audit_mode === 'connected' ? 'authorized profile' : 'public snapshot' }}. “Unknown” or “not observed” never means a missing private management setting.</p>
            <div class="mt-4 space-y-2">
                @foreach ($report->section_analysis as $section)
                    <details class="rounded-xl border border-slate-200 bg-white p-4" wire:key="public-section-{{ md5($section['section']) }}">
                        <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-3 font-bold">
                            <span>{{ $section['section'] }}</span>
                            <span class="text-xs font-semibold text-slate-500">{{ $section['assessed'] }} checked</span>
                        </summary>
                        <dl class="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                            <div><dt class="text-slate-500">Observed</dt><dd class="font-bold">{{ $section['observed'] }}</dd></div>
                            <div><dt class="text-slate-500">Explicit empty</dt><dd class="font-bold">{{ $section['explicit_empty'] }}</dd></div>
                            <div><dt class="text-slate-500">Unknown</dt><dd class="font-bold">{{ $section['unknown'] }}</dd></div>
                            <div><dt class="text-slate-500">Needs confirmation</dt><dd class="font-bold">{{ $section['needs_confirmation'] }}</dd></div>
                        </dl>
                    </details>
                @endforeach
            </div>
        </section>
    @endif

    @if ($report->audit_mode === 'connected' && data_get($report->source_comparison, 'sources'))
        <section aria-labelledby="sources-heading">
            <h3 id="sources-heading" class="text-xl font-black">Sources and verification</h3>
            <div class="mt-3 space-y-2">
                @foreach (data_get($report->source_comparison, 'sources', []) as $source)
                    <div class="rounded-xl border border-slate-200 bg-white p-4"><p class="font-bold">{{ $source['name'] }}</p><p class="mt-1 text-sm text-gray-700">Provider: {{ $source['provider'] }} · Status: {{ str_replace('_', ' ', $source['status']) }} · {{ $source['verification'] }}</p></div>
                @endforeach
            </div>
        </section>
    @endif

    @if ($report->limitations)
        <section aria-labelledby="limitations-heading">
            <h3 id="limitations-heading" class="greplio-section-title">Scope and limitations</h3>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-gray-600">
                @foreach ($report->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach
            </ul>
        </section>
    @endif

    @if ($report->audit_mode !== 'connected')
        <section class="rounded-xl border border-primary-200 bg-primary-50 p-5" aria-labelledby="cta-heading">
            <h3 id="cta-heading" class="greplio-section-title">Want me to manage the improvements?</h3>
            <p class="greplio-body mt-2">After you connect Google, I’ll verify the exact business, retrieve the authorized profile and ask before any public change. Greplio is designed as a $99 per location per month managed service; your current subscription page remains authoritative.</p>
            <form method="POST" action="{{ $token ? route('prospect-reports.convert', ['token' => $token]) : '#' }}" class="mt-4">
                @csrf
                <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700" @disabled(! $token)>Continue with Google</button>
            </form>
        </section>
    @endif

    @if ($inline)
        <section class="border-t border-gray-200 pt-5" aria-labelledby="contact-heading">
            <h3 id="contact-heading" class="greplio-section-title">Get this report by email</h3>
            <p class="greplio-body mt-1">Optional. You can keep using the report without sharing contact details.</p>
            @if ($contactSaved)
                <p class="greplio-success-note" role="status">Thank you. I’ve saved that email for this report only.</p>
            @else
                <form wire:submit="saveContact" class="mt-4 space-y-3">
                    <label for="prospect-email" class="greplio-field-label">Email</label>
                    <input id="prospect-email" wire:model="email" type="email" autocomplete="email" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2 focus:border-primary-600 focus:outline-none focus:ring-2 focus:ring-primary-200">
                    @error('email') <p class="greplio-field-error">{{ $message }}</p> @enderror
                    <label class="flex items-start gap-3 text-sm"><input wire:model="contactConsent" type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-primary-600"> <span>I agree that Greplio may use this email to follow up about this report.</span></label>
                    @error('contactConsent') <p class="greplio-field-error">{{ $message }}</p> @enderror
                    <label class="flex items-start gap-3 text-sm"><input wire:model="marketingConsent" type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-primary-600"> <span>I separately consent to occasional Greplio product updates.</span></label>
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-5 py-3 font-bold text-gray-900 hover:bg-gray-50">{{ $contactSaved ? 'Saved' : 'Save email' }}</button>
                </form>
            @endif
        </section>
    @endif
</article>
