@props(['growth', 'report', 'token' => null, 'connected' => false, 'connectionUuid' => null])

@php
    $priorities = (array) ($growth['priorities'] ?? []);
    $questions = (array) ($growth['questions'] ?? []);
    $prepared = (array) ($growth['prepared'] ?? []);
    $working = (array) ($growth['working'] ?? []);
    $additional = (array) ($growth['additional'] ?? []);
    $conclusion = (array) ($growth['conclusion'] ?? []);
    $factorLabels = app(\App\Services\Prospects\ProspectReportPresentation::class)->growthFactorLabels();
    $priorityBadge = fn (string $priority): array => match ($priority) {
        'high' => ['High priority', 'bg-emerald-100 text-emerald-800'],
        'medium' => ['Medium priority', 'bg-amber-100 text-amber-800'],
        default => ['Lower priority', 'bg-slate-100 text-slate-700'],
    };
    $categoryLabel = fn (string $category): string => match ($category) {
        'market' => 'Market opportunity',
        'confirmation' => 'Needs your answer',
        'measurement' => 'Needs measurement',
        'profile_completeness' => 'Profile completeness',
        'monitoring' => 'Monitoring',
        'integrity' => 'Data integrity',
        default => 'Opportunity',
    };
    $formatVolume = fn ($value): string => is_numeric($value) ? number_format((int) $value).' searches a month' : 'Demand not measured';
@endphp

<div class="space-y-6">
    <div class="rounded-xl bg-primary-50 p-5 text-primary-950">
        <p class="text-base font-semibold leading-7">{{ $conclusion['headline'] ?? 'Greplio reviewed the available evidence for this business.' }}</p>
        @if (! empty($conclusion['top']))
            <p class="mt-2 text-sm leading-6 text-primary-900">The opportunities Greplio is watching most closely are: {{ implode('; ', $conclusion['top']) }}.</p>
        @endif
    </div>

    @if ($priorities !== [])
        <div>
            <h3 class="text-lg font-semibold text-slate-950">Your highest-priority opportunities</h3>
            <div class="mt-3 space-y-4">
                @foreach ($priorities as $opportunity)
                    @php($badge = $priorityBadge($opportunity['priority'] ?? 'low'))
                    <article class="rounded-xl border border-slate-200 bg-white p-5">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h4 class="text-base font-semibold text-slate-950">{{ $opportunity['title'] }}</h4>
                                <p class="mt-1 text-sm text-slate-700">{{ $opportunity['summary'] }}</p>
                            </div>
                            <span class="inline-flex shrink-0 items-center gap-1 rounded-full px-3 py-1 text-xs font-semibold {{ $badge[1] }}">
                                {{ $badge[0] }} · {{ is_numeric($opportunity['score'] ?? null) ? (int) round($opportunity['score']) : '—' }}/100
                            </span>
                        </div>

                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            <span class="inline-flex items-center rounded-full bg-slate-50 px-2 py-1 text-slate-600">
                                {{ $categoryLabel((string) ($opportunity['opportunity_category'] ?? '')) }}
                            </span>
                            @if (is_numeric($opportunity['evidence_coverage'] ?? null))
                                <span class="inline-flex items-center rounded-full bg-slate-50 px-2 py-1 text-slate-600">
                                    {{ (int) round($opportunity['evidence_coverage'] * 100) }}% evidence
                                </span>
                            @endif
                        </div>

                        @if (filled($opportunity['why_it_matters'] ?? null))
                            <p class="mt-2 text-sm leading-6 text-slate-700">{{ $opportunity['why_it_matters'] }}</p>
                        @endif

                        <div class="mt-3 flex flex-wrap gap-2 text-xs">
                            @foreach ((array) ($opportunity['score_breakdown']['factors'] ?? []) as $factor => $value)
                                <span class="inline-flex items-center rounded-md bg-slate-50 px-2 py-1 text-slate-600">
                                    {{ $factorLabels[$factor] ?? $factor }}: {{ is_numeric($value) ? (int) round($value) : 'No data' }}
                                </span>
                            @endforeach
                        </div>

                        @if (filled($opportunity['recommended_improvement'] ?? null))
                            <p class="mt-3 text-sm leading-6 text-slate-800"><span class="font-semibold">What Greplio recommends:</span> {{ $opportunity['recommended_improvement'] }}</p>
                        @endif

                        <details class="mt-3 group">
                            <summary class="cursor-pointer text-sm font-semibold text-primary-700 hover:text-primary-800">Supporting evidence</summary>
                            <div class="mt-2 space-y-1 text-sm text-slate-700">
                                @foreach ((array) ($opportunity['keyword_cluster']['keywords'] ?? []) as $keyword)
                                    <p>Search: “{{ $keyword }}”</p>
                                @endforeach
                                @if (is_numeric($opportunity['keyword_cluster']['search_volume_local'] ?? null))
                                    <p>Local demand: {{ $formatVolume($opportunity['keyword_cluster']['search_volume_local']) }}</p>
                                @endif
                                @if (filled($opportunity['evidence']['strongest_competitor'] ?? null))
                                    <p>Competitor: {{ $opportunity['evidence']['strongest_competitor'] }}</p>
                                @endif
                                @foreach ((array) ($opportunity['success_measurement'] ?? []) as $measurement)
                                    <p>Measured by: {{ $measurement }}</p>
                                @endforeach
                            </div>
                        </details>
                    </article>
                @endforeach
            </div>
        </div>
    @endif

    @if ($questions !== [])
        <div>
            <h3 class="text-lg font-semibold text-slate-950">Questions only you can answer</h3>
            @if ($connected)
                <livewire:growth-opportunity-questions :report-id="$report->id" :connection-uuid="$connectionUuid" />
            @else
                <div class="mt-3 space-y-4">
                    @foreach ($questions as $opportunity)
                        <article class="rounded-xl border border-slate-200 bg-white p-5">
                            <h4 class="text-base font-semibold text-slate-950">{{ $opportunity['title'] }}</h4>
                            <p class="mt-1 text-sm leading-6 text-slate-700">{{ $opportunity['summary'] }}</p>
                            <p class="mt-2 text-sm leading-6 text-slate-700">{{ $opportunity['why_it_matters'] }}</p>
                            <p class="mt-3 text-sm font-semibold text-slate-800">Connect your Google Business Profile so Greplio can record your answer and keep working.</p>
                        </article>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if ($prepared !== [])
        <div>
            <h3 class="text-lg font-semibold text-slate-950">Improvements Greplio can prepare</h3>
            <div class="mt-3 space-y-3">
                @foreach ($prepared as $opportunity)
                    <article class="rounded-xl border border-slate-200 bg-white p-5">
                        <h4 class="text-base font-semibold text-slate-950">{{ $opportunity['title'] }}</h4>
                        <p class="mt-1 text-sm leading-6 text-slate-700">{{ $opportunity['recommended_improvement'] }}</p>
                    </article>
                @endforeach
            </div>
        </div>
    @endif

    @if ($working !== [])
        <div>
            <h3 class="text-lg font-semibold text-slate-950">What is already working</h3>
            <div class="mt-3 space-y-3">
                @foreach ($working as $opportunity)
                    <article class="rounded-xl border border-emerald-200 bg-emerald-50 p-5">
                        <h4 class="text-base font-semibold text-emerald-900">{{ $opportunity['title'] }}</h4>
                        <p class="mt-1 text-sm leading-6 text-emerald-800">{{ $opportunity['summary'] }}</p>
                    </article>
                @endforeach
            </div>
        </div>
    @endif

    @if ($additional !== [])
        <details class="group">
            <summary class="cursor-pointer text-sm font-semibold text-primary-700 hover:text-primary-800">Additional opportunities ({{ count($additional) }})</summary>
            <div class="mt-3 space-y-3">
                @foreach ($additional as $opportunity)
                    <article class="rounded-xl border border-slate-200 bg-white p-5">
                        <h4 class="text-base font-semibold text-slate-950">{{ $opportunity['title'] }}</h4>
                        <p class="mt-1 text-sm leading-6 text-slate-700">{{ $opportunity['summary'] }}</p>
                    </article>
                @endforeach
            </div>
        </details>
    @endif

    @if ($priorities === [] && $questions === [] && $prepared === [] && $working === [])
        <p class="text-sm leading-6 text-slate-700">Greplio did not find a high-confidence opportunity that requires action right now, and will not invent one just to create activity.</p>
    @endif
</div>
