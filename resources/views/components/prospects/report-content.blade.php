@props(['report', 'token' => null, 'inline' => false, 'contactSaved' => false, 'pdfUrl' => null, 'activateUrl' => null])

@php
    $preparedWork = is_array($report->prepared_work) ? $report->prepared_work : [];
    if (isset($preparedWork['review_growth_plan']['steps']) && is_array($preparedWork['review_growth_plan']['steps'])) {
        $preparedWork['review_growth_plan']['steps'] = array_values(array_filter(
            $preparedWork['review_growth_plan']['steps'],
            fn ($step): bool => ! preg_match('/\b(ask|request|invite|encourage|solicit|target)\b.*\b(satisfied|happy|positive|only|best)\b/iu', (string) $step),
        ));
    }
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
        filled(data_get($preparedWork, 'confirmation_requests')),
    ])->filter()->count();
    $activateIsLink = $report->audit_mode === 'connected' && filled($activateUrl);
    $activateFormAction = $activateIsLink
        ? null
        : ($token ? route('prospect-reports.convert', ['token' => $token]) : route('free-audit.google.connect'));
@endphp

<article class="mx-auto max-w-6xl space-y-8">
    <header class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-label="Business overview">
        <h1 class="text-[2.25rem] font-bold leading-tight tracking-tight text-slate-950">{{ $report->audit_mode === 'connected' ? 'Greplio growth audit' : 'Greplio free growth audit' }}</h1>
        <p class="mt-2 break-words text-[1.75rem] font-semibold leading-tight text-slate-900">{{ $report->business_name }}</p>

        <dl class="mt-5 grid gap-x-8 gap-y-3 text-base sm:grid-cols-2">
            @php
                $icon = fn (string $d): string => '<svg class="mr-1.5 inline h-4 w-4 align-[-2px] text-slate-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="'.$d.'"/></svg>';
                $pin = 'M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0ZM19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z';
                $link = 'M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244';
                $phone = 'M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z';
                $clock = 'M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z';
                $star = 'M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z';
            @endphp
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($pin) !!}Address</dt><dd class="mt-1 pl-5 text-slate-900">{{ $report->address ?: 'Not available' }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($pin) !!}Category</dt><dd class="mt-1 pl-5 text-slate-900">{{ $report->category ?: 'Not available' }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($link) !!}Website</dt><dd class="mt-1 pl-5 text-slate-900">{{ data_get($report->business_snapshot, 'website') ?: 'Not available' }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($phone) !!}Telephone</dt><dd class="mt-1 pl-5 text-slate-900">{{ data_get($report->business_snapshot, 'phone') ?: 'Not available' }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($star) !!}Google rating</dt><dd class="mt-1 pl-5 text-slate-900">{{ data_get($report->business_snapshot, 'rating') ?? 'Not available' }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($star) !!}Review count</dt><dd class="mt-1 pl-5 text-slate-900">{{ data_get($report->business_snapshot, 'review_count') !== null ? number_format((int) data_get($report->business_snapshot, 'review_count')) : 'Not available' }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($clock) !!}Audit date</dt><dd class="mt-1 pl-5 text-slate-900">{{ $report->observed_at?->format('j F Y, H:i') }}</dd></div>
            <div><dt class="text-sm font-medium text-slate-600">{!! $icon($clock) !!}Audit type</dt><dd class="mt-1 pl-5 text-slate-900">{{ $report->audit_mode === 'connected' ? 'Connected (authorized Google data)' : 'Public (public data only)' }}</dd></div>
        </dl>

        <div class="mt-6 flex flex-col gap-3 border-t border-slate-100 pt-5 sm:flex-row">
            @if ($activateIsLink)
                <a href="{{ $activateUrl }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">Activate My AI Manager — $99/month</a>
            @else
                <form method="POST" action="{{ $activateFormAction }}" class="m-0">
                    @csrf
                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700 sm:w-auto">Activate My AI Manager — $99/month</button>
                </form>
            @endif
            @if ($pdfUrl)
                <a href="{{ $pdfUrl }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-300 px-5 py-3 text-base font-semibold text-slate-900 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500">Download PDF</a>
            @endif
        </div>
    </header>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="local-visibility-heading">
        <h2 id="local-visibility-heading" class="text-2xl font-semibold text-slate-950">Local visibility</h2>
        @if ($localVisibility['sufficient_evidence'])
            <div class="mt-4 flex flex-col items-start gap-6 sm:flex-row sm:items-center">
                <div class="relative shrink-0" style="width: 8rem; height: 8rem;" role="img" aria-label="Local visibility {{ $lvScore }} out of 100">
                    <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                        <circle cx="60" cy="60" r="45" fill="none" stroke="#e2e8f0" stroke-width="10"></circle>
                        <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $lvRing }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - $lvDash }}"></circle>
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-[3rem] font-bold {{ $lvColor }} sm:text-[4rem]">{{ $lvScore }}%</span>
                        <span class="text-sm font-medium text-slate-600">top 3 sampled</span>
                    </div>
                </div>
                <div>
                    <p class="text-base leading-7 text-slate-800">{{ $localVisibility['top_three_observations'] }} of {{ $localVisibility['valid_observations'] }} valid sampled observations appeared in positions 1–3.</p>
                    <dl class="mt-3 space-y-1 text-base">
                        <div class="flex gap-2"><dt class="text-slate-600">Average rank:</dt><dd class="font-semibold text-slate-950">{{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }}</dd></div>
                        <div class="flex gap-2"><dt class="text-slate-600">Best rank:</dt><dd class="font-semibold text-slate-950">{{ $localVisibility['best_position'] ?? '—' }}</dd></div>
                        <div class="flex gap-2"><dt class="text-slate-600">Top 10 coverage:</dt><dd class="font-semibold text-slate-950">{{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }}</dd></div>
                    </dl>
                </div>
            </div>
        @else
            <p class="mt-3 rounded-lg bg-slate-100 px-4 py-3 text-base font-medium text-slate-800">Not enough evidence for a reliable visibility score.</p>
        @endif
        <p class="mt-4 text-sm leading-6 text-slate-600">{{ $localVisibility['disclaimer'] }}</p>
    </section>

    <div class="space-y-8">
        <section class="rounded-2xl border border-primary-200 bg-primary-50 p-5 text-primary-950 sm:p-6" aria-labelledby="report-summary-heading">
            <p class="text-sm font-bold uppercase tracking-[0.16em] text-primary-700">Executive summary</p>
            <h2 id="report-summary-heading" class="mt-2 text-2xl font-semibold">What I found</h2>
            <p class="mt-3 text-base leading-7">{{ $report->summary }}</p>
        </section>

        @if ($preparedWork)
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5 text-emerald-950 sm:p-6" aria-labelledby="prepared-heading">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h2 id="prepared-heading" class="text-2xl font-semibold">Prepared drafts and requests</h2>
                        <p class="mt-1 text-base leading-6">Publication-ready drafts are shown in green; anything that still needs your answer is shown in amber. Nothing goes live without your approval.</p>
                    </div>
                    <span class="w-fit rounded-full bg-emerald-100 px-3 py-1 text-base font-bold text-emerald-800">{{ $preparedCount }} prepared area{{ $preparedCount === 1 ? '' : 's' }}</span>
                </div>

                @if (filled(data_get($preparedWork, 'confirmation_requests')))
                    <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-950">
                        <h3 class="font-bold">Needs your input</h3>
                        <ul class="mt-2 space-y-2 text-base leading-6">
                            @foreach (data_get($preparedWork, 'confirmation_requests') as $request)
                                <li><strong>{{ $request['topic'] }}</strong> — {{ $request['question'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    @if (filled(data_get($preparedWork, 'description.text')))
                        <div class="rounded-xl border border-emerald-200 bg-white p-4">
                            <h3 class="font-bold">Business description</h3>
                            <p class="mt-2 text-base leading-6 text-slate-800">{{ data_get($preparedWork, 'description.text') }}</p>
                            <p class="mt-2 text-sm font-semibold uppercase tracking-wide {{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'text-emerald-700' : 'text-amber-700' }}">{{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'Ready for approval' : 'Needs confirmation' }}</p>
                        </div>
                    @endif

                    @if (filled(data_get($preparedWork, 'services')))
                        <div class="rounded-xl border border-emerald-200 bg-white p-4">
                            <h3 class="font-bold">Relevant services</h3>
                            <ul class="mt-2 space-y-2 text-base text-slate-800">
                                @foreach (data_get($preparedWork, 'services') as $service)
                                    <li>
                                        <strong>{{ $service['name'] }}</strong>
                                        @if (filled($service['description'] ?? null))
                                            — {{ $service['description'] }}
                                        @else
                                            <span class="text-amber-700">(needs confirmation)</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (filled(data_get($preparedWork, 'google_posts')))
                        <div class="rounded-xl border border-emerald-200 bg-white p-4">
                            <h3 class="font-bold">Proposed Google posts</h3>
                            <ul class="mt-2 space-y-2 text-base text-slate-800">
                                @foreach (data_get($preparedWork, 'google_posts') as $post)
                                    <li>
                                        <strong>{{ $post['title'] }}</strong>
                                        @if (($post['status'] ?? null) !== 'ready_for_approval')
                                            <span class="text-amber-700">(needs confirmation)</span>
                                        @endif
                                        <br>{{ $post['body'] }}
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (filled(data_get($preparedWork, 'photo_shot_list')))
                        <div class="rounded-xl border border-emerald-200 bg-white p-4">
                            <h3 class="font-bold">Photography shot list</h3>
                            <ul class="mt-2 list-disc space-y-1 pl-5 text-base text-slate-800">
                                @foreach (data_get($preparedWork, 'photo_shot_list') as $shot)
                                    <li>{{ $shot }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (filled(data_get($preparedWork, 'review_growth_plan.steps')))
                        <div class="rounded-xl border border-emerald-200 bg-white p-4 sm:col-span-2">
                            <h3 class="font-bold">Review growth plan</h3>
                            <ol class="mt-2 list-decimal space-y-1 pl-5 text-base text-slate-800">
                                @foreach (data_get($preparedWork, 'review_growth_plan.steps') as $step)
                                    <li>{{ $step }}</li>
                                @endforeach
                            </ol>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="ranking-heading">
            <h2 id="ranking-heading" class="text-2xl font-semibold">How your business ranks nearby</h2>
            <p class="mt-1 text-base leading-6 text-slate-800">Sampled Google Maps positions for the searches shown below. The percentage score is in the summary panel.</p>
            @if ($localVisibility['sufficient_evidence'])
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div class="rounded-xl border border-slate-200 p-3">
                        <p class="text-base font-semibold">Top 3 coverage</p>
                        <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['top_three_observations'] }}/{{ $localVisibility['valid_observations'] }}</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-3">
                        <p class="text-base font-semibold">Top 10 coverage</p>
                        <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }}</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-3">
                        <p class="text-base font-semibold">Average observed rank</p>
                        <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }}</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-3">
                        <p class="text-base font-semibold">Not found in sampled depth</p>
                        <p class="mt-1 text-2xl font-bold text-slate-900">{{ $localVisibility['not_found_within_sampled_depth'] }}</p>
                    </div>
                </div>
            @else
                <p class="mt-3 rounded-lg bg-slate-100 px-4 py-3 text-base font-semibold text-slate-800">Not enough sampled evidence for ranking details.</p>
            @endif
        </section>

        @if (data_get($report->search_visibility, 'queries'))
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="queries-heading">
                <h2 id="queries-heading" class="text-2xl font-semibold">Sampled search positions</h2>
                <p class="mt-1 text-base text-slate-700">These are sampled Google Maps positions for the exact searches below, not a universal ranking.</p>
                <ul class="mt-3 space-y-2">
                    @foreach (data_get($report->search_visibility, 'queries') as $query)
                        <li class="rounded-xl border border-slate-200 p-3 text-base">
                            <strong>{{ $query['query'] }}</strong>
                            <span class="ml-2 text-slate-700">{{ $query['status'] === 'provider_failure' ? 'Not available right now.' : ($query['position'] ? 'Shown at sampled position '.$query['position'].'.' : 'Not observed in the sampled results.') }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @php
            $heatmap = data_get($report->search_visibility, 'geographic.0', data_get($report->search_visibility, 'heatmap'));
        @endphp
        @if (filled(data_get($heatmap, 'points')))
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="heatmap-heading">
                <h2 id="heatmap-heading" class="text-2xl font-semibold">Where your business is visible nearby</h2>
                <p class="mt-1 text-base text-slate-700">A bounded scan of "{{ data_get($heatmap, 'keyword') }}" around the business location. Dots show where the listing was observed in sampled Maps results on {{ \Illuminate\Support\Str::of(data_get($heatmap, 'observed_at'))->limit(10, '') }}.</p>
                @php
                    $points = collect(data_get($heatmap, 'points', []))->filter(fn ($p) => is_numeric(data_get($p, 'lat')) && is_numeric(data_get($p, 'lng')));
                @endphp
                @if ($points->isNotEmpty())
                    @php
                        $latMin = (float) $points->min('lat');
                        $latMax = (float) $points->max('lat');
                        $lngMin = (float) $points->min('lng');
                        $lngMax = (float) $points->max('lng');
                        $latSpan = max(0.0001, $latMax - $latMin);
                        $lngSpan = max(0.0001, $lngMax - $lngMin);
                    @endphp
                    <svg viewBox="0 0 320 180" role="img" aria-label="Geographic visibility heatmap" class="mt-4 h-auto w-full rounded-lg border border-slate-200">
                        @foreach ($points as $point)
                            @php
                                $x = 20 + (($point['lng'] - $lngMin) / $lngSpan) * 280;
                                $y = 150 - (($point['lat'] - $latMin) / $latSpan) * 120;
                                $position = data_get($point, 'position');
                                $color = ($point['status'] ?? null) === 'provider_failure' ? '#ef4444' : ($position !== null && $position <= 3 ? '#059669' : ($position !== null && $position <= 10 ? '#d97706' : '#9ca3af'));
                            @endphp
                            <circle cx="{{ round($x, 1) }}" cy="{{ round($y, 1) }}" r="7" fill="{{ $color }}" stroke="#fff" stroke-width="1.5">
                                <title>{{ 'lat '.$point['lat'].', lng '.$point['lng'].' — '.($position !== null ? 'position '.$position : 'not observed') }}</title>
                            </circle>
                        @endforeach
                    </svg>
                    <p class="mt-2 text-sm text-slate-700">Green = shown in the top 3 · Amber = shown in the top 10 · Grey = not observed in the sampled depth · Red = unavailable for that point. This is a snapshot, not a guarantee of future visibility.</p>
                @endif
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
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="opportunities-heading">
            <h2 id="opportunities-heading" class="text-2xl font-semibold">The most valuable opportunities</h2>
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
                        <span class="rounded-full bg-primary-600 px-2.5 py-1 text-sm font-bold text-white">Top priority</span>
                        @if ($isConfirmation)
                            <span class="rounded-full bg-amber-100 px-2.5 py-1 text-sm font-bold text-amber-800">Needs your input</span>
                        @else
                            <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-sm font-bold text-emerald-800">Prepared by Greplio</span>
                        @endif
                        <span class="text-sm font-semibold {{ $accent }}">{{ str_replace('_', ' ', $impact) }}</span>
                    </div>
                    <h3 class="mt-2 text-lg font-semibold text-slate-950">{{ $opportunity['title'] }}</h3>
                    <div class="mt-3 grid gap-3 text-base leading-6 text-slate-800 sm:grid-cols-2">
                        <div><p class="font-bold text-slate-900">What I found</p>{{ $opportunity['observed'] }}</div>
                        <div><p class="font-bold text-slate-900">Why it matters</p>{{ $opportunity['why_it_matters'] }}</div>
                        @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
                            <div><p class="font-bold text-slate-900">What I prepared</p>{{ $opportunity['improvement'] }}</div>
                        @endif
                        <div><p class="font-bold text-slate-900">How Greplio helps</p>{{ $opportunity['greplio_can_help'] ?? 'I can prepare and manage this with your approval.' }}</div>
                    </div>
                </article>
            @empty
                <p class="mt-2 text-base text-slate-700">I did not find a substantial immediate weakness in the information I could verify, and I won't invent one.</p>
            @endforelse
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="readiness-heading">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="max-w-3xl">
                    <h2 id="readiness-heading" class="text-2xl font-semibold">Profile optimization</h2>
                    <p class="mt-1 text-base leading-6 text-slate-800">{{ $readiness['explanation'] }}</p>
                </div>
                @if ($readiness['score'] !== null)
                    <div class="flex min-w-0 flex-col items-center gap-4 sm:flex-row">
                        <div class="relative shrink-0" style="width: 7rem; height: 7rem;" role="img" aria-label="Profile optimization score {{ $score }} out of 100">
                            <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                                <circle cx="60" cy="60" r="45" fill="none" stroke="#e2e8f0" stroke-width="10"></circle>
                                <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $scoreRing }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - $scoreDash }}"></circle>
                            </svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center">
                                <span class="text-3xl font-semibold {{ $scoreColor }}">{{ $score }}</span>
                                <span class="text-sm font-semibold uppercase tracking-wide text-slate-700">/100</span>
                            </div>
                        </div>
                        <div>
                            <div class="text-lg font-semibold {{ $scoreColor }}">{{ $readiness['label'] }}</div>
                            <p class="mt-1 max-w-[13rem] text-sm leading-5 text-slate-700">{{ $readiness['explanation'] }}</p>
                        </div>
                    </div>
                @else
                    <div class="rounded-lg bg-slate-100 px-4 py-3 text-base font-semibold text-slate-800">Not enough evidence</div>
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
                            <span class="font-semibold text-slate-950">{{ $component['label'] }}</span>
                            <span class="text-base font-semibold {{ $component['score'] === null ? 'text-slate-700' : 'text-slate-800' }}">{{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</span>
                        </div>
                        <div class="mt-2 h-2 rounded-full bg-slate-100">
                            <div class="h-2 rounded-full {{ $componentColor }}" style="width: {{ $width }}%"></div>
                        </div>
                        <p class="mt-2 text-sm leading-5 text-slate-700">{{ $component['explanation'] }}</p>
                    </div>
                @endforeach
            </div>

            @if ($report->strengths)
                <div class="mt-5 border-t border-slate-100 pt-5">
                    <h3 class="text-base font-bold text-slate-950">What's already working</h3>
                    <ul class="mt-3 grid gap-2 sm:grid-cols-2">
                        @foreach ($report->strengths as $strength)
                            <li class="flex gap-2 rounded-lg border border-emerald-200 bg-emerald-50 p-2.5 text-sm leading-6 text-emerald-950"><span aria-hidden="true" class="font-bold">✓</span><span>{{ $strength }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>

        @if (data_get($report->competitor_comparison, 'competitors'))
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="comparison-heading">
                <h2 id="comparison-heading" class="text-2xl font-semibold">How you compare nearby</h2>
                <p class="mt-1 text-base text-slate-700">Selected from the sampled Maps results by category and market overlap, not by review count alone.</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-left text-base">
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
                        <h3 class="text-base font-bold text-slate-900">Rating</h3>
                        @php
                            $yourRating = is_numeric(data_get($report->business_snapshot, 'rating')) ? (float) data_get($report->business_snapshot, 'rating') : null;
                        @endphp
                        @foreach (array_merge([['name' => $report->business_name, 'rating' => $yourRating]], collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => ['name' => $c['name'], 'rating' => is_numeric($c['rating'] ?? null) ? (float) $c['rating'] : null])->all()) as $ratingRow)
                            <div class="mt-2">
                                <div class="flex justify-between text-sm text-slate-800"><span>{{ $ratingRow['name'] }}</span><span>{{ $ratingRow['rating'] === null ? '—' : number_format($ratingRow['rating'], 1) }}</span></div>
                                <div class="mt-1 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-primary-600" style="width: {{ $ratingRow['rating'] === null ? 0 : min(100, (int) round(($ratingRow['rating'] / 5) * 100)) }}%"></div></div>
                            </div>
                        @endforeach
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-slate-900">Review volume</h3>
                        @php
                            $maxReviews = max(1, (int) data_get($report->business_snapshot, 'review_count'), ...collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => (int) ($c['review_count'] ?? 0))->all());
                        @endphp
                        @foreach (array_merge([['name' => $report->business_name, 'reviews' => (int) data_get($report->business_snapshot, 'review_count')]], collect(data_get($report->competitor_comparison, 'competitors', []))->map(fn ($c) => ['name' => $c['name'], 'reviews' => (int) ($c['review_count'] ?? 0)])->all()) as $reviewRow)
                            <div class="mt-2">
                                <div class="flex justify-between text-sm text-slate-800"><span>{{ $reviewRow['name'] }}</span><span>{{ $reviewRow['reviews'] > 0 ? number_format($reviewRow['reviews']) : '—' }}</span></div>
                                <div class="mt-1 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-primary-600" style="width: {{ $reviewRow['reviews'] > 0 ? min(100, (int) round(($reviewRow['reviews'] / $maxReviews) * 100)) : 0 }}%"></div></div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        @if (data_get($report->search_demand, 'keywords'))
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="search-demand-heading">
                <h2 id="search-demand-heading" class="text-2xl font-semibold">What customers search for online</h2>
                <p class="mt-1 text-base text-slate-700">Country-level Google keyword estimates for {{ data_get($report->search_demand, 'country') ?? 'the business market' }}. These are search-volume estimates, not Google Business Profile impressions or guaranteed customers.</p>
                @php
                    $maxVolume = max(1, (int) collect(data_get($report->search_demand, 'keywords'))->max('search_volume'));
                @endphp
                <ul class="mt-4 space-y-3">
                    @foreach (collect(data_get($report->search_demand, 'keywords'))->sortByDesc('search_volume')->take(8) as $keyword)
                        <li class="text-base">
                            <div class="flex items-center justify-between gap-3">
                                <span class="font-semibold text-slate-900">{{ $keyword['keyword'] }}</span>
                                <span class="text-slate-700">{{ is_numeric($keyword['search_volume']) ? number_format((int) $keyword['search_volume']).' monthly searches' : 'No volume estimate' }}</span>
                            </div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100">
                                <div class="h-2 rounded-full bg-primary-600" style="width: {{ is_numeric($keyword['search_volume']) ? max(0, min(100, (int) round(((int) $keyword['search_volume'] / $maxVolume) * 100))) : 0 }}%"></div>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if (data_get($report->search_demand, 'limitations'))
                    <p class="mt-3 text-sm text-slate-700">{{ implode(' ', data_get($report->search_demand, 'limitations')) }}</p>
                @endif
            </section>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" aria-labelledby="service-heading">
            <h2 id="service-heading" class="text-2xl font-semibold">What Greplio manages for $99/month</h2>
            <ul class="mt-3 space-y-3 text-base leading-6 text-slate-800">
                <li>I prepare the exact description, services, posts and photography your profile needs, and only change it after you approve.</li>
                <li>I keep an eye on sampled local visibility, reviews and nearby competitors, and tell you what is worth working on next.</li>
                <li>You approve or pause my work at any time. I never publish posts, replies or profile changes without your go-ahead.</li>
            </ul>
            <p class="mt-3 text-sm leading-6 text-slate-600">Greplio is a done-for-you Google Business Profile manager. Prepared improvements are drafts until you approve them.</p>
        </section>

        <details class="rounded-xl border border-slate-200 bg-white p-4">
            <summary class="cursor-pointer font-bold">Expandable technical details</summary>
            @if ($report->section_analysis)
                <div class="mt-4 space-y-2">
                    @foreach ($report->section_analysis as $section)
                        <div class="rounded-lg border border-slate-100 p-3 text-base">
                            <p class="font-semibold">{{ $section['section'] }}</p>
                            <p class="text-slate-700">{{ $section['assessed'] }} checked · {{ $section['observed'] }} observed · {{ $section['unknown'] }} unknown · {{ $section['needs_confirmation'] }} need confirmation</p>
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($report->audit_mode === 'connected' && data_get($report->source_comparison, 'sources'))
                <div class="mt-4 space-y-2">
                    @foreach (data_get($report->source_comparison, 'sources', []) as $source)
                        <p class="text-base text-slate-800"><strong>{{ $source['name'] }}</strong> — {{ $source['provider'] }} · {{ str_replace('_', ' ', $source['status']) }}</p>
                    @endforeach
                </div>
            @endif
            @if ($report->limitations)
                <ul class="mt-4 list-disc space-y-1 pl-5 text-base text-slate-700">
                    @foreach ($report->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach
                </ul>
            @endif
        </details>

        @if ($inline)
            <section class="border-t border-gray-200 pt-5" aria-labelledby="contact-heading">
                <h2 id="contact-heading" class="text-2xl font-semibold">Get this report by email</h2>
                <p class="mt-1 text-base text-slate-700">Optional. You can keep using the report without sharing contact details.</p>
                @if ($contactSaved)
                    <p class="mt-2 text-base font-semibold text-emerald-700">Thank you. I've saved that email for this report only.</p>
                @else
                    <form wire:submit="saveContact" class="mt-4 space-y-3">
                        <label for="prospect-email" class="block text-base font-semibold">Email</label>
                        <input id="prospect-email" wire:model="email" type="email" autocomplete="email" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                        @error('email') <p class="text-base text-red-600">{{ $message }}</p> @enderror
                        <label class="flex items-start gap-3 text-base"><input wire:model="contactConsent" type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-primary-600"> <span>I agree that Greplio may use this email to follow up about this report.</span></label>
                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-5 py-3 font-bold text-slate-900 hover:bg-gray-50">{{ $contactSaved ? 'Saved' : 'Save email' }}</button>
                    </form>
                @endif
            </section>
        @endif
    </div>
</article>
