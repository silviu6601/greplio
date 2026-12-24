@props(['report', 'token' => null, 'pdfUrl' => null, 'detailedUrl' => null])

@php
    $presentation = app(\App\Services\Prospects\ProspectReportPresentation::class)->forReport($report);
    $localVisibility = $presentation['local_visibility'];
    $reputation = $presentation['reputation'];
    $decisionFactors = $presentation['customer_decision_factors'] ?? [];
    $summary = $presentation['growth_summary'] ?? [];
    $headline = trim((string) ($presentation['v3_headline'] ?? $summary['headline'] ?? $presentation['thirty_second_summary'] ?? ''));
    if ($headline === '') {
        $headline = 'Here is how more customers can find and choose '.$report->business_name.'.';
    }
    $opportunities = collect($presentation['opportunities'])->take(3)->values();
    $grids = collect(app(\App\Services\Prospects\LocalVisibilityService::class)->authoritativeScans((array) $report->search_visibility)['current'])
        ->filter(fn (array $scan): bool => (($scan['points'] ?? []) !== []))
        ->values()
        ->all();
    $perKeyword = collect($presentation['ranking_intelligence']['per_keyword'])->keyBy('keyword');
    $calculator = $presentation['calculator'];
    $reviews = is_numeric($reputation['review_count'] ?? null) ? (int) $reputation['review_count'] : null;
    $rating = is_numeric($reputation['rating'] ?? null) ? number_format((float) $reputation['rating'], 1) : null;
    $visibilityTop3 = is_numeric($localVisibility['top_three_observations'] ?? null) ? (int) $localVisibility['top_three_observations'] : 0;
    $visibilityValid = is_numeric($localVisibility['valid_observations'] ?? null) ? (int) $localVisibility['valid_observations'] : 0;
    $ownerQuestions = collect($presentation['owner_questions']);
    $websiteServices = collect(data_get($report->business_understanding, 'dimensions.services_products.value', []))
        ->merge(collect(data_get($report->business_snapshot, 'services', [])))
        ->map(fn (mixed $service): string => trim((string) (is_array($service) ? ($service['name'] ?? '') : $service)))
        ->filter()
        ->unique()
        ->take(9)
        ->values();
    $preparedWork = $presentation['prepared_work'];
    $preparedStates = $presentation['prepared_states'];
@endphp

<style>
    .v3-report { --v3-purple-700:#6523d0; --v3-purple-950:#1f0a3f; --v3-line:#e7e1f1; }
    .v3-report .hero-v3 { background:linear-gradient(180deg,#3d157e,#6523d0 55%,#5b1fbf); color:#fff; }
    .v3-report .btn-hero-v3 { background:#fff; color:#4f1ca3; }
    .v3-report .rank-1-3 { background:#15803d; color:#fff; }
    .v3-report .rank-4-10 { background:#84cc16; color:#1f0a3f; }
    .v3-report .rank-11-20 { background:#f59e0b; color:#1f0a3f; }
    .v3-report .rank-none { background:#fff; border:2px solid #dc2626; color:#7f1d1d; }
    .v3-report .map-cell { display:inline-grid; place-items:center; width:26px; height:26px; border-radius:999px; font-size:11px; font-weight:800; }
    .v3-report details > summary { cursor:pointer; color:#6523d0; font-weight:800; }
    .v3-report .scroll-offset { scroll-margin-top:90px; }
    @media (max-width:639px) {
        .v3-report .map-cell { width:24px; height:24px; font-size:10px; }
    }
</style>

<article class="v3-report mx-auto max-w-3xl space-y-8 text-base leading-7 text-slate-900">
    <section id="opening" class="hero-v3 -mx-4 -mt-8 px-4 pb-10 pt-6 sm:-mx-6 sm:-mt-12 sm:rounded-3xl sm:px-10">
        <p class="text-sm font-bold uppercase tracking-[0.14em] text-purple-200">Your growth report</p>
        <h1 class="mt-3 max-w-3xl text-[26px] font-black leading-tight tracking-tight sm:text-5xl">{{ $headline }}</h1>
        <p class="mt-4 max-w-2xl text-lg font-semibold leading-7 text-purple-100 sm:text-xl sm:leading-8">Here are three changes to help more customers find and choose {{ $report->business_name }}.</p>
        <div class="mt-6 flex flex-wrap gap-3">
            <a href="#growth-actions" class="btn-hero-v3 inline-flex min-h-12 items-center justify-center rounded-xl px-6 text-base font-bold text-purple-900 shadow-lg hover:bg-purple-50">Show me my 3 growth opportunities</a>
        </div>
        <div class="mt-7 inline-flex items-center gap-3 rounded-xl bg-white/10 px-4 py-3">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white font-black text-purple-900">G</span>
            <span>
                <strong class="block">{{ $report->business_name }}</strong>
                <span class="block text-sm text-purple-100">{{ $report->address }}</span>
            </span>
        </div>
        <p class="mt-6 max-w-2xl text-base leading-7 text-purple-100">We checked {{ $perKeyword->count() }} relevant {{ \Illuminate\Support\Str::plural('search', $perKeyword->count()) }}, each across 100 nearby locations around your audited listing.</p>

        <dl class="mt-8 grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="rounded-2xl bg-white p-5 text-slate-950 shadow-sm">
                <dt class="text-sm font-semibold text-slate-500">Top-three Google Maps visibility</dt>
                <dd class="mt-2 text-4xl font-black tracking-tight">
                    @if ($visibilityValid > 0)
                        {{ $visibilityTop3 }}<span class="text-lg font-bold text-slate-500"> of {{ $visibilityValid }}</span>
                    @else
                        Not measured
                    @endif
                </dd>
                <dd class="mt-1 text-sm text-slate-500">Across the current sampled searches.</dd>
            </div>
            <div class="rounded-2xl bg-white p-5 text-slate-950 shadow-sm">
                <dt class="text-sm font-semibold text-slate-500">Google reviews</dt>
                <dd class="mt-2 text-4xl font-black tracking-tight">{{ $reviews ?? '—' }}</dd>
                <dd class="mt-1 text-sm text-slate-500">@if ($rating) Rated {{ $rating }} stars @else Rating unavailable @endif</dd>
            </div>
            <div class="rounded-2xl bg-white p-5 text-slate-950 shadow-sm">
                <dt class="text-sm font-semibold text-slate-500">Personalized opportunities</dt>
                <dd class="mt-2 text-4xl font-black tracking-tight">{{ $opportunities->count() }}</dd>
                <dd class="mt-1 text-sm text-slate-500">Each one needs your confirmation.</dd>
            </div>
        </dl>
    </section>

    <section id="decision" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">What customers compare before they call</h2>
        <p class="mt-2 text-base text-slate-600">These are the factors people most often put in their top three when choosing a local business, compared with what public data shows for your listing.</p>
        <div class="mt-5 overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-slate-100 text-xs font-bold uppercase tracking-wide text-slate-500">
                    <tr><th class="px-4 py-3">What customers compare</th><th class="px-4 py-3">What we saw for you</th><th class="px-4 py-3">Status</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($decisionFactors as $factor)
                        <tr>
                            <td class="px-4 py-3 align-top"><strong>{{ $factor['factor'] }}</strong><br><span class="text-xs text-slate-500">{{ $factor['percent'] }}%</span></td>
                            <td class="px-4 py-3 text-slate-700">{{ $factor['what_we_saw'] }}</td>
                            <td class="px-4 py-3 align-top">
                                <span @class([
                                    'inline-flex rounded-full px-3 py-1 text-xs font-bold',
                                    'bg-emerald-100 text-emerald-800' => $factor['status'] === 'Working for you',
                                    'bg-amber-100 text-amber-800' => in_array($factor['status'], ['Needs your confirmation', 'Biggest opportunity'], true),
                                    'bg-slate-100 text-slate-600' => ! in_array($factor['status'], ['Working for you', 'Needs your confirmation', 'Biggest opportunity'], true),
                                ])>{{ $factor['status'] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs leading-5 text-slate-500">Percentages are from BrightLocal’s <em>Consumer Search Behavior Decisions</em> (15 July 2026), a panel of 1,227 US consumers. They describe consumers as a group, not a forecast for any one business.</p>
    </section>

    <section id="visibility" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">Where customers find you</h2>
        <p class="mt-2 text-base text-slate-600">Each search was checked at 100 sampled locations around your listed address. These are sampled Google Maps positions, not customer traffic or lost sales.</p>

        <div class="mt-5 space-y-3">
            @foreach ($perKeyword as $keyword => $row)
                @php
                    $found = (int) ($row['found'] ?? 0);
                    $top3 = (int) ($row['top_three'] ?? 0);
                    $top10 = (int) ($row['top_ten'] ?? 0);
                    $notFound = (int) ($row['not_found'] ?? 0);
                    $valid = (int) ($row['valid_points'] ?? 0);
                    $seg1 = $valid > 0 ? ($top3 / $valid * 100) : 0;
                    $seg2 = $valid > 0 ? (($top10 - $top3) / $valid * 100) : 0;
                    $seg3 = $valid > 0 ? (($found - $top10) / $valid * 100) : 0;
                    $seg4 = $valid > 0 ? ($notFound / $valid * 100) : 0;
                @endphp
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="font-bold text-slate-950">“{{ $keyword }}”</h3>
                        <p class="text-sm text-slate-600"><strong>{{ $found }} of {{ $valid }}</strong> in the first 20 · {{ $top3 }} in the top three</p>
                    </div>
                    <div class="mt-3 flex h-4 gap-0.5 overflow-hidden rounded-full bg-slate-100" role="img" aria-label="{{ $keyword }} ranking categories">
                        <span class="rank-1-3" style="width:{{ $seg1 }}%"></span>
                        <span class="rank-4-10" style="width:{{ $seg2 }}%"></span>
                        <span class="rank-11-20" style="width:{{ $seg3 }}%"></span>
                        <span class="rank-none" style="width:{{ $seg4 }}%"></span>
                    </div>
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-500">
                        <span><strong>{{ $top3 }}</strong> 1–3</span>
                        <span><strong>{{ $top10 - $top3 }}</strong> 4–10</span>
                        <span><strong>{{ $found - $top10 }}</strong> 11–20</span>
                        <span><strong>{{ $notFound }}</strong> not in first 20</span>
                    </div>
                </div>
            @endforeach
        </div>

        @if ($grids !== [])
            <details class="mt-5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <summary>See the full coordinate grid</summary>
                <div class="mt-3 flex flex-wrap gap-2">
                    @foreach ($grids as $index => $grid)
                        <button type="button" data-v3-keyword="{{ $index }}" class="v3-keyword-btn rounded-full border border-slate-300 px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-50" @if($index === 0) aria-pressed="true" @else aria-pressed="false" @endif>{{ $grid['keyword'] }}</button>
                    @endforeach
                </div>
                <div id="v3-coordinate-map" class="mt-4 grid gap-1" style="grid-template-columns:repeat(10, 26px);" aria-live="polite"></div>
                <p class="mt-3 text-sm text-slate-600"><span class="rank-1-3 inline-grid h-6 w-6 place-items-center rounded-full text-xs font-black">1</span> Positions 1–3 &nbsp; <span class="rank-4-10 inline-grid h-6 w-6 place-items-center rounded-full text-xs font-black">4</span> Positions 4–10 &nbsp; <span class="rank-11-20 inline-grid h-6 w-6 place-items-center rounded-full text-xs font-black">11</span> Positions 11–20 &nbsp; <span class="rank-none inline-grid h-6 w-6 place-items-center rounded-full text-xs font-black">–</span> Not in first 20</p>
            </details>
        @endif
    </section>

    <section id="competitors" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">Who customers see instead</h2>
        <p class="mt-2 text-base text-slate-600">Your listing beside the businesses that appeared most often in the same measured searches. A rating or review count is one part of the comparison, not a complete explanation of position.</p>
        <div class="mt-5 overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-slate-100 text-xs font-bold uppercase tracking-wide text-slate-500">
                    <tr><th class="px-4 py-3">Business</th><th class="px-4 py-3">Google rating</th><th class="px-4 py-3">Reviews</th><th class="px-4 py-3">Top-three appearances</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($presentation['competitors'] as $row)
                        <tr @if($row['is_subject']) class="bg-blue-50" @endif>
                            <td class="px-4 py-3 font-semibold text-slate-900">{{ $row['name'] }}@if($row['is_subject']) <span class="block text-[11px] font-bold uppercase tracking-wide text-blue-700">Your audited listing</span>@endif</td>
                            <td class="px-4 py-3">{{ $row['rating'] ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $row['review_count'] ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $row['top_three_cells'] }} of {{ $row['cell_denominator'] ?: 0 }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs leading-5 text-slate-500">Top three means positions 1–3 in the measured searches across the sampled grid. These are sampled Google Maps appearances, not proof that any competitor is taking customers.</p>
    </section>

    <section id="growth-actions" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">Your first three moves</h2>
        <div class="mt-5 space-y-4">
            @forelse ($opportunities as $index => $opportunity)
                <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-start gap-3">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-purple-100 text-sm font-black text-purple-900">{{ $index + 1 }}</span>
                        <div>
                            <h3 class="font-bold text-slate-950">{{ $opportunity['title'] ?? 'Improvement opportunity' }}</h3>
                            <dl class="mt-4 space-y-4">
                                <div><dt class="text-xs font-bold uppercase tracking-wide text-blue-700">What we saw</dt><dd class="mt-1 text-sm text-slate-700">{{ $opportunity['observed'] ?? 'No additional detail was retained.' }}</dd></div>
                                <div><dt class="text-xs font-bold uppercase tracking-wide text-blue-700">Why customers care</dt><dd class="mt-1 text-sm text-slate-700">{{ $opportunity['why_it_matters'] ?? 'This affects how easily a customer can find and choose the business.' }}</dd></div>
                                <div><dt class="text-xs font-bold uppercase tracking-wide text-blue-700">Greplio does</dt><dd class="mt-1 text-sm text-slate-700">{{ $opportunity['greplio_can_help'] ?? 'Prepares the change for your review and approval.' }}</dd></div>
                                <div><dt class="text-xs font-bold uppercase tracking-wide text-blue-700">You do</dt><dd class="mt-1 text-sm text-slate-700">{{ $opportunity['owner_does'] ?? $opportunity['owner_action'] ?? 'Review and approve the change before it is published.' }}</dd></div>
                            </dl>
                        </div>
                    </div>
                </article>
            @empty
                <div class="rounded-2xl border border-slate-200 bg-white p-5 text-slate-600 shadow-sm">No high-confidence action was generated from the available evidence; the owner can start by confirming the Google profile and services.</div>
            @endforelse
        </div>

        <details class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <summary>Prepared work and drafts</summary>
            <div class="mt-4 space-y-3">
                <div>
                    <h3 class="font-bold text-slate-950">Proposed services list</h3>
                    <p class="text-sm text-slate-600">Website-derived suggestions stay unconfirmed until you select them.</p>
                    <div id="v3-prepared-services" class="mt-2 flex flex-wrap gap-2">
                        @foreach ($websiteServices as $service)
                            <span class="rounded-full border border-slate-300 bg-white px-3 py-1 text-sm font-semibold text-slate-600">{{ $service }}</span>
                        @endforeach
                        @if ($websiteServices->isEmpty())
                            <span class="text-sm text-slate-500">No website service suggestions were retained.</span>
                        @endif
                    </div>
                </div>
                @if (filled(data_get($preparedWork, 'description.text')))
                    <div>
                        <h3 class="font-bold text-slate-950">Draft business description</h3>
                        <p class="mt-2 rounded-xl border-l-4 border-blue-600 bg-slate-50 p-3 text-sm">{{ data_get($preparedWork, 'description.text') }}</p>
                    </div>
                @endif
                @if (filled(data_get($preparedWork, 'review_invitation.text')))
                    <div>
                        <h3 class="font-bold text-slate-950">Review-request message</h3>
                        <p class="mt-2 rounded-xl border-l-4 border-blue-600 bg-slate-50 p-3 text-sm">{{ data_get($preparedWork, 'review_invitation.text') }}</p>
                    </div>
                @endif
                <p class="text-xs text-slate-500">Nothing has been published. Drafts use only confirmed services and facts.</p>
            </div>
        </details>
    </section>

    <section id="monthly" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">What Greplio does each month</h2>
        <div class="mt-5 overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-slate-100 text-xs font-bold uppercase tracking-wide text-slate-500">
                    <tr><th class="px-4 py-3">What Greplio does</th><th class="px-4 py-3">Status</th><th class="px-4 py-3">How you can tell</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($presentation['recurring']['plan']['groups'] ?? [] as $group)
                        @foreach ($group['items'] ?? [] as $item)
                            <tr>
                                <td class="px-4 py-3 text-slate-700">{{ $item['text'] ?? '' }}</td>
                                <td class="px-4 py-3"><span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">{{ $item['available'] ?? 'Planned' }}</span></td>
                                <td class="px-4 py-3 text-slate-700">{{ $item['measure'] ?? 'Review and approve.' }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-5 rounded-2xl bg-slate-950 p-6 text-white">
            <p class="text-sm font-bold uppercase tracking-wide text-purple-200">The planned AI Manager</p>
            <p class="mt-2 text-3xl font-black">${{ $presentation['ai_manager_price'] }} / month per location</p>
            <p class="mt-2 text-sm text-purple-100">This plan is not available to purchase yet. Today’s audit and prepared drafts are the first step.</p>
        </div>
    </section>

    <section id="break-even" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">What would one extra job mean?</h2>
        <div class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block text-sm font-bold text-slate-800">Average revenue per additional job (USD)
                    <input id="v3-job-revenue" type="number" step="0.01" value="{{ $calculator['customer_value'] }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
                <label class="block text-sm font-bold text-slate-800">Direct cost per additional job (USD)
                    <input id="v3-direct-cost" type="number" step="0.01" value="0" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                </label>
            </div>
            <div id="v3-break-even-result" class="mt-4 rounded-xl bg-blue-50 p-4 text-blue-950">
                <p class="text-4xl font-black"><span id="v3-break-even-jobs">—</span> <span class="text-base font-bold">additional jobs needed per month</span></p>
                <p id="v3-break-even-summary" class="mt-1 text-sm">Enter a positive contribution to calculate the break-even illustration.</p>
            </div>
            <details class="mt-4">
                <summary>How this calculation works</summary>
                <p class="mt-2 text-sm text-slate-600">Required jobs = ceiling(99 ÷ (job revenue − direct job costs)). This is a break-even illustration, not a customer acquisition forecast.</p>
            </details>
        </div>
    </section>

    <section id="service-questionnaire" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">Which services do you actually offer?</h2>
        <p class="mt-2 text-base text-slate-600">{{ $websiteServices->count() }} possible services were found on your website. They stay suggestions until you confirm them.</p>
        <fieldset class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <legend class="sr-only">Services you currently offer</legend>
            <div class="flex flex-wrap gap-2">
                @foreach ($websiteServices as $service)
                    <label class="inline-flex items-center gap-2 rounded-full border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">
                        <input type="checkbox" value="{{ $service }}" class="v3-service-input h-4 w-4 accent-purple-700">{{ $service }}
                    </label>
                @endforeach
                @if ($websiteServices->isEmpty())
                    <p class="text-sm text-slate-500">No website-derived service suggestions were retained.</p>
                @endif
            </div>
            <div class="mt-4 rounded-xl bg-blue-50 p-4">
                <p class="text-sm font-bold text-blue-900">Proposed services list</p>
                <p id="v3-service-summary" class="mt-1 text-sm text-slate-600">0 confirmed services.</p>
            </div>
            <p class="mt-3 text-xs text-slate-500">Your selections are not saved on this page, and nothing is published automatically.</p>
        </fieldset>
    </section>

    <section id="get-started" class="scroll-offset">
        <div class="rounded-3xl bg-gradient-to-b from-purple-900 to-purple-700 p-7 text-white shadow-lg sm:p-9">
            <h2 class="text-2xl font-black tracking-tight">Start with a free Greplio account</h2>
            <p class="mt-2 text-purple-100">This report is a preview. Create a free account to keep your next steps together.</p>
            <a href="{{ route('register') }}" class="mt-6 inline-flex min-h-12 items-center justify-center rounded-xl bg-white px-6 text-base font-bold text-purple-900 hover:bg-purple-50">Create my free account</a>
            <ol class="mt-6 list-decimal space-y-1 pl-5 text-sm text-purple-50">
                <li>Create your free account now.</li>
                <li>Connect the correct Google profile when you’re ready.</li>
                <li>Confirm your business information and services.</li>
                <li>Review and approve changes before publishing.</li>
            </ol>
            <p class="mt-4 text-xs text-purple-100">The planned $99/month AI Manager is not purchasable yet. This page does not save selections or publish anything.</p>
        </div>
    </section>

    <section id="appendix" class="scroll-offset">
        <h2 class="text-2xl font-black tracking-tight text-slate-950">Technical evidence</h2>
        <details class="mt-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <summary>Measurement methodology</summary>
            <p class="mt-2 text-sm text-slate-600">{{ implode(' ', $presentation['methodology'] ?? []) }}</p>
        </details>
        <details class="mt-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <summary>Identity matching</summary>
            <p class="mt-2 text-sm text-slate-600">{{ $presentation['identity_verification']['summary'] ?? 'The audited listing was matched by its stable Google place identifier and address. Separate listings are never merged.' }}</p>
        </details>
        @if ($detailedUrl)
            <a href="{{ $detailedUrl }}" class="mt-4 inline-block rounded-lg border border-slate-300 px-4 py-2 text-sm font-bold text-slate-700 hover:bg-slate-50">View the detailed technical audit</a>
        @endif
    </section>
</article>

<script>
    (() => {
        const grids = @json($grids, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        const map = document.getElementById('v3-coordinate-map');
        const buttons = [...document.querySelectorAll('[data-v3-keyword]')];
        const renderGrid = (index) => {
            if (!map) return;
            const scan = grids[index] ?? grids[0];
            map.replaceChildren();
            const cells = [];
            for (let row = 0; row < 10; row += 1) {
                for (let col = 0; col < 10; col += 1) {
                    const point = (scan.points ?? []).find((p) => Number(p.row) === row && Number(p.column) === col);
                    const span = document.createElement('span');
                    const position = point && point.position !== null && Number.isFinite(Number(point.position)) ? Number(point.position) : null;
                    span.className = 'map-cell ' + (position === null ? 'rank-none' : position <= 3 ? 'rank-1-3' : position <= 10 ? 'rank-4-10' : 'rank-11-20');
                    span.textContent = position === null ? '–' : String(position);
                    span.title = position === null ? `Row ${row + 1}, column ${col + 1}: not in first 20` : `Row ${row + 1}, column ${col + 1}: position ${position}`;
                    map.appendChild(span);
                }
            }
            buttons.forEach((btn, i) => btn.setAttribute('aria-pressed', i === index ? 'true' : 'false'));
        };
        buttons.forEach((btn, i) => btn.addEventListener('click', () => renderGrid(i)));
        renderGrid(0);

        const revenue = document.getElementById('v3-job-revenue');
        const cost = document.getElementById('v3-direct-cost');
        const jobs = document.getElementById('v3-break-even-jobs');
        const summary = document.getElementById('v3-break-even-summary');
        const calc = () => {
            const rev = Number(revenue.value);
            const c = Number(cost.value);
            if (!Number.isFinite(rev) || !Number.isFinite(c) || rev <= 0 || c < 0 || rev - c <= 0) {
                jobs.textContent = '—';
                summary.textContent = 'Use positive revenue and a direct cost that is less than the revenue.';
                return;
            }
            const needed = Math.ceil(99 / (rev - c));
            jobs.textContent = needed.toLocaleString('en-US');
            summary.textContent = `At $${rev.toLocaleString('en-US', {maximumFractionDigits: 2})} revenue and $${c.toLocaleString('en-US', {maximumFractionDigits: 2})} cost, each job contributes $${(rev - c).toLocaleString('en-US', {maximumFractionDigits: 2})}.`;
        };
        if (revenue && cost) {
            revenue.addEventListener('input', calc);
            cost.addEventListener('input', calc);
            calc();
        }

        const serviceInputs = [...document.querySelectorAll('.v3-service-input')];
        const serviceSummary = document.getElementById('v3-service-summary');
        const syncServices = () => {
            const selected = serviceInputs.filter((input) => input.checked).map((input) => input.value);
            if (serviceSummary) {
                serviceSummary.textContent = selected.length === 0
                    ? '0 confirmed services.'
                    : `${selected.length} confirmed service${selected.length === 1 ? '' : 's'}: ${selected.join(', ')}.`;
            }
        };
        serviceInputs.forEach((input) => input.addEventListener('change', syncServices));
        syncServices();
    })();
</script>
