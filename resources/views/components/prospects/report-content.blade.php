@props(['report', 'token' => null, 'inline' => false, 'contactSaved' => false])

<article class="space-y-6">
    <header>
        <p class="text-sm font-semibold text-primary-700">Public Google Business Profile review</p>
        <h2 class="greplio-page-title mt-1">{{ $report->business_name }}</h2>
        <p class="greplio-body mt-1">{{ $report->address }}</p>
        <p class="greplio-supporting mt-2">Observed {{ $report->observed_at?->format('j F Y, H:i T') }}. Public data only.</p>
    </header>

    <section class="rounded-xl bg-primary-50 p-4 text-primary-950" aria-labelledby="report-summary-heading">
        <h3 id="report-summary-heading" class="greplio-section-title">What I found</h3>
        <p class="mt-2 leading-7">{{ $report->summary }}</p>
    </section>

    @if ($report->business_snapshot)
        <section aria-labelledby="profile-overview-heading">
            <h3 id="profile-overview-heading" class="greplio-section-title">Public profile overview</h3>
            <dl class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-lg border border-gray-200 p-3"><dt class="text-xs font-semibold uppercase text-gray-500">Category</dt><dd class="mt-1 font-semibold">{{ data_get($report->business_snapshot, 'category', 'Not observed') ?: 'Not observed' }}</dd></div>
                <div class="rounded-lg border border-gray-200 p-3"><dt class="text-xs font-semibold uppercase text-gray-500">Rating</dt><dd class="mt-1 font-semibold">{{ data_get($report->business_snapshot, 'rating') ?? 'Not observed' }}</dd></div>
                <div class="rounded-lg border border-gray-200 p-3"><dt class="text-xs font-semibold uppercase text-gray-500">Reviews</dt><dd class="mt-1 font-semibold">{{ data_get($report->business_snapshot, 'review_count') !== null ? number_format((int) data_get($report->business_snapshot, 'review_count')) : 'Not observed' }}</dd></div>
                <div class="rounded-lg border border-gray-200 p-3"><dt class="text-xs font-semibold uppercase text-gray-500">Website</dt><dd class="mt-1 truncate font-semibold">{{ data_get($report->business_snapshot, 'website') ? 'Observed' : 'Not observed' }}</dd></div>
            </dl>
        </section>
    @endif

    @if ($report->strengths)
        <section aria-labelledby="strengths-heading">
            <h3 id="strengths-heading" class="greplio-section-title">What’s already working</h3>
            <ul class="mt-3 space-y-2">
                @foreach ($report->strengths as $strength)
                    <li class="flex gap-3 text-sm leading-6 text-gray-700"><span aria-hidden="true" class="text-green-700">✓</span><span>{{ $strength }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if (data_get($report->competitor_comparison, 'competitors'))
        <section aria-labelledby="comparison-heading">
            <h3 id="comparison-heading" class="greplio-section-title">Nearby comparison</h3>
            <p class="greplio-body mt-1">These businesses were selected from the sampled Maps results by category and market overlap, not by review count alone.</p>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead><tr class="border-b border-gray-200"><th class="p-2">Business</th><th class="p-2">Category</th><th class="p-2">Rating</th><th class="p-2">Reviews</th><th class="p-2">Best sampled position</th></tr></thead>
                    <tbody>
                        <tr class="border-b border-gray-100 bg-primary-50/40"><th class="p-2">{{ $report->business_name }}</th><td class="p-2">{{ $report->category ?: 'Not observed' }}</td><td class="p-2">{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</td><td class="p-2">{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</td><td class="p-2">Your listing</td></tr>
                        @foreach (data_get($report->competitor_comparison, 'competitors', []) as $competitor)
                            <tr class="border-b border-gray-100"><th class="p-2 font-medium">{{ $competitor['name'] }}</th><td class="p-2">{{ $competitor['category'] ?: 'Not observed' }}</td><td class="p-2">{{ $competitor['rating'] ?? '—' }}</td><td class="p-2">{{ $competitor['review_count'] ?? '—' }}</td><td class="p-2">{{ $competitor['sampled_best_position'] ?? '—' }}</td></tr>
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
                    <li class="rounded-lg border border-gray-200 p-3 text-sm"><strong>{{ $query['query'] }}</strong><span class="ml-2 text-gray-600">{{ $query['position'] ? 'shown at sampled position '.$query['position'] : 'not observed within the sampled depth' }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section aria-labelledby="opportunities-heading">
        <h3 id="opportunities-heading" class="greplio-section-title">The most useful next steps</h3>
        @forelse ($report->opportunities ?? [] as $opportunity)
            <article class="mt-3 rounded-xl border border-gray-200 p-4">
                <h4 class="font-bold text-gray-950">{{ $opportunity['title'] }}</h4>
                <p class="mt-2 text-sm leading-6 text-gray-700"><strong>Observed:</strong> {{ $opportunity['observed'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>Comparison:</strong> {{ $opportunity['comparison'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>Why it matters:</strong> {{ $opportunity['why_it_matters'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>What to improve:</strong> {{ $opportunity['improvement'] }}</p>
                <p class="mt-1 text-sm leading-6 text-gray-700"><strong>How I can help:</strong> {{ $opportunity['greplio_can_help'] }}</p>
                @if ($opportunity['requires_confirmation'] ?? false)
                    <p class="mt-2 text-xs font-semibold text-amber-800">This requires owner confirmation or authorized access.</p>
                @endif
            </article>
        @empty
            <p class="greplio-body mt-2">I did not find a substantial immediate weakness in the public information I could verify. I won’t invent one to create a sales opportunity.</p>
        @endforelse
    </section>

    @if ($report->limitations)
        <section aria-labelledby="limitations-heading">
            <h3 id="limitations-heading" class="greplio-section-title">Scope and limitations</h3>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm leading-6 text-gray-600">
                @foreach ($report->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach
            </ul>
        </section>
    @endif

    <section class="rounded-xl border border-primary-200 bg-primary-50 p-5" aria-labelledby="cta-heading">
        <h3 id="cta-heading" class="greplio-section-title">Want me to manage the improvements?</h3>
        <p class="greplio-body mt-2">After you connect Google, I’ll verify the exact business, retrieve the authorized profile and ask before any public change. Greplio is designed as a $99 per location per month managed service; your current subscription page remains authoritative.</p>
        <form method="POST" action="{{ $token ? route('prospect-reports.convert', ['token' => $token]) : '#' }}" class="mt-4">
            @csrf
            <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700" @disabled(! $token)>Continue with Google</button>
        </form>
    </section>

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
