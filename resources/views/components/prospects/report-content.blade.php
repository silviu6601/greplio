@props(['report', 'token' => null, 'inline' => false, 'contactSaved' => false])

@php
    $preparedWork = is_array($report->prepared_work) ? $report->prepared_work : [];
    $readiness = app(\App\Services\Prospects\ProfileReadinessScore::class)->compute($report);
    $score = $readiness['score'];
    $scoreColor = $score === null ? 'text-slate-700' : ($score < 60 ? 'text-red-600' : ($score <= 90 ? 'text-amber-600' : 'text-emerald-600'));
    $scoreRing = $score === null ? '#94a3b8' : ($score < 60 ? '#dc2626' : ($score <= 90 ? '#d97706' : '#059669'));
    $scoreDash = $score === null ? 0 : (int) round(($score / 100) * 282.74);
    $localVisibility = app(\App\Services\Prospects\LocalVisibilityService::class)->computeForReport($report);
    $lvScore = $localVisibility['score'];
    $lvColor = $lvScore === null ? 'text-slate-700' : ($lvScore < 60 ? 'text-red-600' : ($lvScore <= 90 ? 'text-amber-600' : 'text-emerald-600'));
    $lvRing = $lvScore === null ? '#94a3b8' : ($lvScore < 60 ? '#dc2626' : ($lvScore <= 90 ? '#d97706' : '#059669'));
    $lvDash = $lvScore === null ? 0 : (int) round(($lvScore / 100) * 282.74);
    $preparedCount = collect([
        filled(data_get($preparedWork, 'description.text')),
        filled(data_get($preparedWork, 'services')),
        filled(data_get($preparedWork, 'google_posts')),
        filled(data_get($preparedWork, 'photo_shot_list')),
        filled(data_get($preparedWork, 'review_growth_plan.steps')),
    ])->filter()->count();
@endphp

<article class="space-y-8">
    <header class="rounded-2xl bg-slate-950 p-5 text-white sm:p-8">
        <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.2em] text-primary-300">{{ $report->audit_mode === 'connected' ? 'Greplio connected growth audit' : 'Greplio public growth audit' }}</p>
                <h2 class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">{{ $report->business_name }}</h2>
                <p class="mt-2 text-[15px] leading-6 text-slate-300">{{ $report->address }}</p>
                <p class="mt-3 text-xs text-slate-400">Observed {{ $report->observed_at?->format('j F Y, H:i T') }} · {{ $report->audit_mode === 'connected' ? 'Authorized Google data' : 'Public data only' }}</p>
            </div>
            <div class="flex flex-col gap-3">
                <div class="grid grid-cols-2 gap-2 sm:min-w-56">
                    <div class="rounded-xl border border-white/10 bg-white/5 p-3"><span class="block text-xs text-slate-400">Rating</span><strong class="mt-1 block text-2xl">{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</strong></div>
                    <div class="rounded-xl border border-white/10 bg-white/5 p-3"><span class="block text-xs text-slate-400">Reviews</span><strong class="mt-1 block text-2xl">{{ data_get($report->business_snapshot, 'review_count') !== null ? number_format((int) data_get($report->business_snapshot, 'review_count')) : '—' }}</strong></div>
                </div>
                @if ($localVisibility['sufficient_evidence'])
                    <div class="flex items-center gap-3">
                        <div class="relative shrink-0" style="width: 6rem; height: 6rem;" role="img" aria-label="Local visibility {{ $lvScore }} out of 100">
                            <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                                <circle cx="60" cy="60" r="45" fill="none" stroke="rgba(255,255,255,0.2)" stroke-width="10"></circle>
                                <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $lvRing }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - $lvDash }}"></circle>
                            </svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center">
                                <span class="text-2xl font-bold {{ $lvColor }}">{{ $lvScore }}</span>
                                <span class="text-[11px] font-semibold text-slate-300">/100</span>
                            </div>
                        </div>
                        <div>
                            <div class="text-[15px] font-semibold {{ $lvColor }}">Local visibility</div>
                            <p class="mt-1 max-w-[11rem] text-xs leading-5 text-slate-300">Top-three sampled Maps presence.</p>
                        </div>
                    </div>
                @endif
                @if ($report->audit_mode === 'connected')
                    <a href="#activate" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-[15px] font-bold text-white shadow-sm hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">Activate AI Manager</a>
                @endif
            </div>
        </div>
    </header>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="local-visibility-heading">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h3 id="local-visibility-heading" class="text-xl font-semibold">Local visibility</h3>
                <p class="mt-1 text-[15px] leading-6 text-slate-800">How often this business appeared in the top three sampled Google Maps results for its commercial searches.</p>
            </div>
            @if ($localVisibility['sufficient_evidence'])
                <div class="rounded-xl bg-slate-50 p-4 text-slate-800">
                    <p class="text-2xl font-bold {{ $lvColor }}">{{ $lvScore }}%</p>
                    <p class="mt-1 text-[15px] text-slate-700">{{ $localVisibility['top_three_observations'] }} of {{ $localVisibility['valid_observations'] }} valid observations in top 3</p>
                </div>
            @else
                <p class="rounded-lg bg-slate-100 px-4 py-3 text-[15px] font-semibold text-slate-800">Not enough evidence</p>
            @endif
        </div>

        @if ($localVisibility['sufficient_evidence'])
            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl border border-slate-200 p-3">
                    <p class="text-[15px] font-semibold">Average rank</p>
                    <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }}</p>
                </div>
                <div class="rounded-xl border border-slate-200 p-3">
                    <p class="text-[15px] font-semibold">Top 10 coverage</p>
                    <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }}</p>
                </div>
                <div class="rounded-xl border border-slate-200 p-3">
                    <p class="text-[15px] font-semibold">Not found</p>
                    <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['not_found_within_sampled_depth'] }}</p>
                </div>
            </div>
        @endif

        <p class="mt-3 text-[15px] leading-6 text-slate-700">{{ $localVisibility['disclaimer'] }}</p>
    </section>

    <section class="rounded-2xl border border-primary-200 bg-primary-50 p-5 text-primary-950 sm:p-6" aria-labelledby="report-summary-heading">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="max-w-3xl">
                <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary-700">Executive summary</p>
                <h3 id="report-summary-heading" class="mt-2 text-xl font-semibold">What I found</h3>
                <p class="mt-3 text-base leading-7">{{ $report->summary }}</p>
            </div>
            @if ($report->audit_mode === 'connected')
                <a href="#activate" class="shrink-0 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-[15px] font-bold text-white shadow-sm hover:bg-primary-700">Activate AI Manager</a>
            @endif
        </div>
    </section>

    @if ($preparedWork)
        <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5 text-emerald-950 sm:p-6" aria-labelledby="prepared-heading">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h3 id="prepared-heading" class="text-xl font-semibold">What Greplio has already prepared</h3>
                    <p class="mt-1 text-[15px] leading-6">Drafts are prepared from your authorized profile and public evidence. Nothing goes live without your approval.</p>
                </div>
                <span class="rounded-full bg-emerald-100 px-3 py-1 text-[15px] font-bold text-emerald-800">{{ $preparedCount }} prepared area{{ $preparedCount === 1 ? '' : 's' }}</span>
            </div>

            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                @if (filled(data_get($preparedWork, 'description.text')))
                    <div class="rounded-xl border border-emerald-200 bg-white p-4">
                        <h4 class="font-bold">Business description</h4>
                        <p class="mt-2 text-[15px] leading-6 text-gray-800">{{ data_get($preparedWork, 'description.text') }}</p>
                        <p class="mt-2 text-xs font-semibold uppercase tracking-wide text-emerald-700">{{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'Ready for approval' : 'Needs confirmation' }}</p>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'services')))
                    <div class="rounded-xl border border-emerald-200 bg-white p-4">
                        <h4 class="font-bold">Relevant services</h4>
                        <ul class="mt-2 space-y-2 text-[15px] text-gray-800">
                            @foreach (data_get($preparedWork, 'services') as $service)
                                <li><strong>{{ $service['name'] }}</strong> — {{ $service['description'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'google_posts')))
                    <div class="rounded-xl border border-emerald-200 bg-white p-4">
                        <h4 class="font-bold">First Google posts</h4>
                        <ul class="mt-2 space-y-2 text-[15px] text-gray-800">
                            @foreach (data_get($preparedWork, 'google_posts') as $post)
                                <li><strong>{{ $post['title'] }}</strong><br>{{ $post['body'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'photo_shot_list')))
                    <div class="rounded-xl border border-emerald-200 bg-white p-4">
                        <h4 class="font-bold">Photography shot list</h4>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-[15px] text-gray-800">
                            @foreach (data_get($preparedWork, 'photo_shot_list') as $shot)
                                <li>{{ $shot }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'review_growth_plan.steps')))
                    <div class="rounded-xl border border-emerald-200 bg-white p-4 sm:col-span-2">
                        <h4 class="font-bold">Review growth plan</h4>
                        <ol class="mt-2 list-decimal space-y-1 pl-5 text-[15px] text-gray-800">
                            @foreach (data_get($preparedWork, 'review_growth_plan.steps') as $step)
                                <li>{{ $step }}</li>
                            @endforeach
                        </ol>
                    </div>
                @endif
            </div>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="readiness-heading">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="max-w-3xl">
                <h3 id="readiness-heading" class="text-xl font-semibold">Profile optimization</h3>
                <p class="mt-1 text-[15px] leading-6 text-slate-800">{{ $readiness['explanation'] }}</p>
            </div>
            @if ($readiness['score'] !== null)
                <div class="flex min-w-0 flex-col items-center gap-4 sm:flex-row">
                    <div class="relative shrink-0" style="width: 7rem; height: 7rem;" role="img" aria-label="Profile readiness score {{ $score }} out of 100">
                        <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                            <circle cx="60" cy="60" r="45" fill="none" stroke="#e2e8f0" stroke-width="10"></circle>
                            <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $scoreRing }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - $scoreDash }}"></circle>
                        </svg>
                        <div class="absolute inset-0 flex flex-col items-center justify-center">
                            <span class="text-3xl font-semibold {{ $scoreColor }}">{{ $score }}</span>
                            <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-700">/100</span>
                        </div>
                    </div>
                    <div>
                        <div class="text-lg font-semibold {{ $scoreColor }}">{{ $readiness['label'] }}</div>
                        <p class="mt-1 max-w-[13rem] text-xs leading-5 text-slate-700">{{ $readiness['explanation'] }}</p>
                    </div>
                </div>
            @else
                <div class="rounded-lg bg-slate-100 px-4 py-3 text-[15px] font-semibold text-slate-800">Not enough evidence</div>
            @endif
        </div>

        <div class="mt-5 grid gap-3 sm:grid-cols-2">
            @foreach ($readiness['components'] as $component)
                @php
                    $width = $component['score'] === null ? 0 : max(0, min(100, (int) $component['score']));
                    $componentColor = $component['score'] === null ? 'bg-slate-300' : ($component['score'] < 60 ? 'bg-red-500' : ($component['score'] <= 90 ? 'bg-amber-500' : 'bg-emerald-500'));
                @endphp
                <div class="rounded-xl border border-slate-200 p-3">
                    <div class="flex items-center justify-between gap-3">
                        <span class="font-semibold text-gray-950">{{ $component['label'] }}</span>
                        <span class="text-[15px] font-semibold {{ $component['score'] === null ? 'text-slate-700' : 'text-slate-800' }}">{{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</span>
                    </div>
                    <div class="mt-2 h-2 rounded-full bg-slate-100">
                        <div class="h-2 rounded-full {{ $componentColor }}" style="width: {{ $width }}%"></div>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-slate-700">{{ $component['explanation'] }}</p>
                </div>
            @endforeach
        </div>

        <p class="mt-4 text-xs text-slate-700">{{ $readiness['disclaimer'] }}</p>
    </section>

    @if ($report->strengths)
        <section aria-labelledby="strengths-heading">
            <h3 id="strengths-heading" class="text-xl font-semibold">What's already working</h3>
            <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                @foreach ($report->strengths as $strength)
                    <li class="flex gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-[15px] leading-6 text-emerald-950"><span aria-hidden="true" class="font-bold">✓</span><span>{{ $strength }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @php
        $priorityMap = [
            'search_relevance' => 0,
            'trust_reputation' => 1,
            'customer_decision' => 2,
            'customer_experience' => 3,
            'accuracy' => 4,
            'measurement' => 5,
        ];
        $sortedOpportunities = collect($report->opportunities ?? [])
            ->sortBy(fn (array $opportunity): array => [
                $priorityMap[$opportunity['impact_category'] ?? 'customer_experience'] ?? 3,
                ($opportunity['requires_confirmation'] ?? false) ? 1 : 0,
            ])
            ->values();
    @endphp
    <section aria-labelledby="opportunities-heading">
        <h3 id="opportunities-heading" class="text-xl font-semibold">The most valuable opportunities</h3>
        @forelse ($sortedOpportunities as $opportunity)
            @php
                $impact = $opportunity['impact_category'] ?? 'customer_experience';
                $isConfirmation = (bool) ($opportunity['requires_confirmation'] ?? false);
                $accent = match ($impact) {
                    'search_relevance' => 'text-emerald-700 border-emerald-200',
                    'trust_reputation' => 'text-amber-700 border-amber-200',
                    'customer_decision' => 'text-blue-700 border-blue-200',
                    'accuracy' => 'text-red-700 border-red-200',
                    default => 'text-slate-800 border-gray-200',
                };
            @endphp
            <article class="mt-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-primary-600 px-2.5 py-1 text-xs font-bold text-white">Top priority</span>
                    @if ($isConfirmation)
                        <span class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-800">Needs your input</span>
                    @else
                        <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800">Prepared by Greplio</span>
                    @endif
                    <span class="text-xs font-semibold {{ $accent }}">{{ str_replace('_', ' ', $impact) }}</span>
                </div>
                <h4 class="mt-2 text-lg font-semibold text-gray-950">{{ $opportunity['title'] }}</h4>
                <div class="mt-3 grid gap-3 text-[15px] leading-6 text-slate-800 sm:grid-cols-2">
                    <div><p class="font-bold text-gray-900">What I found</p>{{ $opportunity['observed'] }}</div>
                    <div><p class="font-bold text-gray-900">Why it matters</p>{{ $opportunity['why_it_matters'] }}</div>
                    @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
                        <div><p class="font-bold text-gray-900">What I prepared</p>{{ $opportunity['improvement'] }}</div>
                    @endif
                    <div><p class="font-bold text-gray-900">How Greplio helps</p>{{ $opportunity['greplio_can_help'] ?? 'I can prepare and manage this with your approval.' }}</div>
                </div>
            </article>
        @empty
            <p class="mt-2 text-[15px] text-slate-700">I did not find a substantial immediate weakness in the information I could verify, and I won't invent one.</p>
        @endforelse
    </section>

    @if (data_get($report->search_visibility, 'queries'))
        <section aria-labelledby="demand-heading">
            <h3 id="demand-heading" class="text-xl font-semibold">What nearby customers search for</h3>
            <p class="mt-1 text-[15px] text-slate-700">These are sampled Google Maps positions for the exact searches below, not a universal ranking.</p>
            <ul class="mt-3 space-y-2">
                @foreach (data_get($report->search_visibility, 'queries') as $query)
                    <li class="rounded-xl border border-slate-200 p-3 text-[15px]">
                        <strong>{{ $query['query'] }}</strong>
                        <span class="ml-2 text-slate-700">
                            {{ $query['status'] === 'provider_failure' ? 'Not available right now.' : ($query['position'] ? 'Shown at sampled position '.$query['position'].'.' : 'Not observed in the sampled results.') }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @php($heatmap = data_get($report->search_visibility, 'geographic.0', data_get($report->search_visibility, 'heatmap')))
    @if (filled(data_get($heatmap, 'points')))
        <section aria-labelledby="heatmap-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 id="heatmap-heading" class="text-xl font-semibold">Where your business is visible nearby</h3>
            <p class="mt-1 text-[15px] text-slate-700">A bounded scan of "{{ data_get($heatmap, 'keyword') }}" around the business location. Dots show where the listing was observed in sampled Maps results on {{ \Illuminate\Support\Str::of(data_get($heatmap, 'observed_at'))->limit(10, '') }}.</p>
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
                <p class="mt-2 text-xs text-slate-700">Green = shown in the top 3 · Amber = shown in the top 10 · Grey = not observed in the sampled depth · Red = unavailable for that point. This is a snapshot, not a guarantee of future visibility.</p>
            @endif
        </section>
    @endif

    @if (data_get($report->search_demand, 'keywords'))
        <section aria-labelledby="search-demand-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 id="search-demand-heading" class="text-xl font-semibold">What customers search for online</h3>
            <p class="mt-1 text-[15px] text-slate-700">Country-level Google keyword estimates for {{ data_get($report->search_demand, 'country') ?? 'the business market' }}. These are search-volume estimates, not Google Business Profile impressions or guaranteed customers.</p>
            @php($maxVolume = max(1, (int) collect(data_get($report->search_demand, 'keywords'))->max('search_volume')))
            <ul class="mt-4 space-y-3">
                @foreach (collect(data_get($report->search_demand, 'keywords'))->sortByDesc('search_volume')->take(8) as $keyword)
                    <li class="text-[15px]">
                        <div class="flex items-center justify-between gap-3">
                            <span class="font-semibold text-gray-900">{{ $keyword['keyword'] }}</span>
                            <span class="text-slate-700">{{ is_numeric($keyword['search_volume']) ? number_format((int) $keyword['search_volume']).' monthly searches' : 'No volume estimate' }}</span>
                        </div>
                        <div class="mt-1 h-2 rounded-full bg-slate-100">
                            <div class="h-2 rounded-full bg-primary-600" style="width: {{ is_numeric($keyword['search_volume']) ? max(0, min(100, (int) round(((int) $keyword['search_volume'] / $maxVolume) * 100))) : 0 }}%"></div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if (data_get($report->search_demand, 'limitations'))
                <p class="mt-3 text-xs text-slate-700">{{ implode(' ', data_get($report->search_demand, 'limitations')) }}</p>
            @endif
        </section>
    @elseif (data_get($report->search_demand, 'status'))
        <section aria-labelledby="search-demand-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 id="search-demand-heading" class="text-xl font-semibold">What customers search for online</h3>
            <p class="mt-2 text-[15px] text-slate-700">{{ implode(' ', data_get($report->search_demand, 'limitations', ['Search-demand estimates were not available for this report.'])) }}</p>
        </section>
    @endif

    @if (data_get($report->competitor_comparison, 'competitors'))
        <section aria-labelledby="comparison-heading">
            <h3 id="comparison-heading" class="text-xl font-semibold">How you compare nearby</h3>
            <p class="mt-1 text-[15px] text-slate-700">Selected from the sampled Maps results by category and market overlap, not by review count alone.</p>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-left text-[15px]">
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
                    <h4 class="text-[15px] font-bold text-gray-900">Rating</h4>
                    @php($yourRating = is_numeric(data_get($report->business_snapshot, 'rating')) ? (float) data_get($report->business_snapshot, 'rating') : null)
                    @foreach (array_merge([['name' => $report->business_name, 'rating' => $yourRating]], collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => ['name' => $c['name'], 'rating' => is_numeric($c['rating'] ?? null) ? (float) $c['rating'] : null])->all()) as $ratingRow)
                        <div class="mt-2">
                            <div class="flex justify-between text-xs text-slate-800"><span>{{ $ratingRow['name'] }}</span><span>{{ $ratingRow['rating'] === null ? '—' : number_format($ratingRow['rating'], 1) }}</span></div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-primary-600" style="width: {{ $ratingRow['rating'] === null ? 0 : min(100, (int) round(($ratingRow['rating'] / 5) * 100)) }}%"></div></div>
                        </div>
                    @endforeach
                </div>
                <div>
                    <h4 class="text-[15px] font-bold text-gray-900">Review volume</h4>
                    @php($maxReviews = max(1, (int) data_get($report->business_snapshot, 'review_count'), ...collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => (int) ($c['review_count'] ?? 0))->all()))
                    @foreach (array_merge([['name' => $report->business_name, 'reviews' => (int) data_get($report->business_snapshot, 'review_count')]], collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => ['name' => $c['name'], 'reviews' => (int) ($c['review_count'] ?? 0)])->all()) as $reviewRow)
                        <div class="mt-2">
                            <div class="flex justify-between text-xs text-slate-800"><span>{{ $reviewRow['name'] }}</span><span>{{ $reviewRow['reviews'] > 0 ? number_format($reviewRow['reviews']) : '—' }}</span></div>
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
        <h3 id="calculator-heading" class="text-xl font-semibold">Explore the possible upside</h3>
        <p class="mt-1 text-[15px] text-slate-700">This is an illustrative scenario, not a forecast. Adjust the assumptions to see a hypothetical outcome compared with the $99/month service.</p>
        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            <label class="block text-[15px]"><span class="font-semibold">Additional profile visits / month</span><input type="range" min="0" max="5000" step="50" x-model="visits" class="mt-2 w-full accent-primary-600"><input type="number" min="0" max="100000" step="1" inputmode="numeric" x-model="visits" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
            <label class="block text-[15px]"><span class="font-semibold">Enquiry rate (%)</span><input type="range" min="0" max="20" step="0.5" x-model="enquiryPct" class="mt-2 w-full accent-primary-600"><input type="number" min="0" max="100" step="0.5" inputmode="decimal" x-model="enquiryPct" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
            <label class="block text-[15px]"><span class="font-semibold">Customer conversion rate (%)</span><input type="range" min="0" max="100" step="1" x-model="conversionPct" class="mt-2 w-full accent-primary-600"><input type="number" min="0" max="100" step="1" inputmode="numeric" x-model="conversionPct" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
            <label class="block text-[15px]"><span class="font-semibold">Average customer value (USD)</span><input type="range" min="0" max="2000" step="10" x-model="value" class="mt-2 w-full accent-primary-600"><input type="number" min="0" max="1000000" step="1" inputmode="numeric" x-model="value" class="mt-1 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2"></label>
        </div>
        <div class="mt-4 rounded-xl bg-primary-50 p-4 text-[15px] text-primary-950">
            <p>In this scenario you could gain about <strong x-text="fmt(enquiries)">$0</strong> in enquiries and <strong x-text="fmt(revenue)">$0</strong> in revenue, compared with the <strong>$99/month</strong> Greplio service.</p>
        </div>
        <p class="mt-2 text-xs text-slate-700">Every value is an editable assumption. Greplio does not guarantee additional visits, customers or revenue; actual performance depends on the market and the changes Greplio manages with your approval.</p>
    </section>

    <section aria-labelledby="plan-heading" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 id="plan-heading" class="text-xl font-semibold">Your first 30 days with Greplio</h3>
        @if (data_get($report, 'management_plan'))
            <ol class="mt-4 space-y-4">
                @foreach ($report->management_plan as $week)
                    @php($weekAccent = match ((int) ($week['week'] ?? 1)) { 1 => 'border-emerald-400', 2 => 'border-primary-400', 3 => 'border-amber-400', default => 'border-slate-300' })
                    <li class="rounded-xl border border-slate-100 border-l-4 {{ $weekAccent }} bg-white p-4">
                        <div class="flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-primary-600 text-xs font-bold text-white">Week {{ $week['week'] }}</span>
                            <h4 class="text-[15px] font-semibold text-gray-950">{{ $week['title'] }}</h4>
                        </div>
                        <p class="mt-2 text-[15px] leading-6 text-slate-800">{{ $week['detail'] }}</p>
                        @if (filled($week['benefit'] ?? null))
                            <p class="mt-1 text-[15px] leading-6 text-slate-700"><strong>Why it matters:</strong> {{ $week['benefit'] }}</p>
                        @endif
                        @if (filled($week['requires'] ?? null))
                            <p class="mt-1 text-[15px] leading-6 text-slate-700"><strong>What you need to do:</strong> {{ $week['requires'] }}</p>
                        @endif
                        <p class="mt-1 text-xs font-semibold uppercase tracking-wide text-slate-700">{{ $week['owner'] }}</p>
                    </li>
                @endforeach
            </ol>
        @else
            <ol class="mt-4 list-decimal space-y-2 pl-5 text-[15px] text-slate-800">
                <li>I verify the key business facts and prepare the exact description, services and contact details that are missing or unclear.</li>
                <li>You approve only what needs your input, and I keep a read-only watch on everything else.</li>
                <li>I monitor local visibility and reputation signals, then report what changed and what to work on next.</li>
                <li>You get a clear monthly report and can approve or pause my work at any time.</li>
            </ol>
        @endif
        <p class="mt-3 text-[15px] text-slate-700">Greplio is a done-for-you Google Business Profile manager at $99/month per location. I prepare the work and only make a change after you approve it.</p>
    </section>

    @if ($report->audit_mode === 'connected')
        <section id="activate" class="rounded-2xl bg-slate-950 p-6 text-white sm:p-8" aria-labelledby="activate-heading">
            <h3 id="activate-heading" class="text-2xl font-semibold">Let Greplio manage the improvements</h3>
            <p class="mt-3 max-w-2xl text-[15px] leading-6 text-slate-300">For $99/month per location, I prepare the improvements, ask before any public change, and keep your profile moving forward every month.</p>
            <div class="mt-5 flex flex-col gap-3 sm:flex-row">
                <a href="/plan/start" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-6 py-3 font-bold text-white hover:bg-primary-700">Activate AI Manager</a>
                <a href="#local-visibility-heading" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-white/20 px-6 py-3 font-bold text-white hover:bg-white/10">Review my visibility</a>
            </div>
        </section>
    @endif

    <details class="rounded-xl border border-slate-200 bg-white p-4">
        <summary class="cursor-pointer font-bold">Expandable technical details</summary>
        @if ($report->section_analysis)
            <div class="mt-4 space-y-2">
                @foreach ($report->section_analysis as $section)
                    <div class="rounded-lg border border-slate-100 p-3 text-[15px]">
                        <p class="font-semibold">{{ $section['section'] }}</p>
                        <p class="text-slate-700">{{ $section['assessed'] }} checked · {{ $section['observed'] }} observed · {{ $section['unknown'] }} unknown · {{ $section['needs_confirmation'] }} need confirmation</p>
                    </div>
                @endforeach
            </div>
        @endif
        @if ($report->audit_mode === 'connected' && data_get($report->source_comparison, 'sources'))
            <div class="mt-4 space-y-2">
                @foreach (data_get($report->source_comparison, 'sources', []) as $source)
                    <p class="text-[15px] text-slate-800"><strong>{{ $source['name'] }}</strong> — {{ $source['provider'] }} · {{ str_replace('_', ' ', $source['status']) }}</p>
                @endforeach
            </div>
        @endif
        @if ($report->limitations)
            <ul class="mt-4 list-disc space-y-1 pl-5 text-[15px] text-slate-700">
                @foreach ($report->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach
            </ul>
        @endif
    </details>

    @if ($report->audit_mode !== 'connected')
        <section class="rounded-xl border border-primary-200 bg-primary-50 p-5" aria-labelledby="cta-heading">
            <h3 id="cta-heading" class="text-xl font-semibold">Have Greplio manage the improvements</h3>
            <p class="mt-2 text-[15px] text-slate-800">After you connect Google, I verify the exact business, retrieve the authorized profile and ask before any public change. Greplio is $99 per location per month.</p>
            <form method="POST" action="{{ $token ? route('prospect-reports.convert', ['token' => $token]) : '#' }}" class="mt-4">
                @csrf
                <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700" @disabled(! $token)>Connect Google</button>
            </form>
        </section>
    @endif

    @if ($inline)
        <section class="border-t border-gray-200 pt-5" aria-labelledby="contact-heading">
            <h3 id="contact-heading" class="text-xl font-semibold">Get this report by email</h3>
            <p class="mt-1 text-[15px] text-slate-700">Optional. You can keep using the report without sharing contact details.</p>
            @if ($contactSaved)
                <p class="mt-2 text-[15px] font-semibold text-emerald-700">Thank you. I've saved that email for this report only.</p>
            @else
                <form wire:submit="saveContact" class="mt-4 space-y-3">
                    <label for="prospect-email" class="block text-[15px] font-semibold">Email</label>
                    <input id="prospect-email" wire:model="email" type="email" autocomplete="email" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                    @error('email') <p class="text-[15px] text-red-600">{{ $message }}</p> @enderror
                    <label class="flex items-start gap-3 text-[15px]"><input wire:model="contactConsent" type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-primary-600"> <span>I agree that Greplio may use this email to follow up about this report.</span></label>
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-5 py-3 font-bold text-gray-900 hover:bg-gray-50">{{ $contactSaved ? 'Saved' : 'Save email' }}</button>
                </form>
            @endif
        </section>
    @endif
</article>
