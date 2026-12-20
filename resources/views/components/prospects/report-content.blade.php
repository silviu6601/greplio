@props(['report', 'token' => null, 'inline' => false, 'contactSaved' => false, 'pdfUrl' => null, 'activateUrl' => null])

@php
    $presentation = app(\App\Services\Prospects\ProspectReportPresentation::class)->forReport($report);
        $t = fn (string $text): string => $presentation['l10n'][$text] ?? app(\App\Services\Prospects\ReportLocalizer::class)->translate($text, $presentation['market']['code']);
    $preparedWork = $presentation['prepared_work'];
    $readiness = $presentation['profile_readiness'];
    $localVisibility = $presentation['local_visibility'];
    $competitorRows = $presentation['competitors'];
    $competitorIntelligence = $presentation['competitor_intelligence'];
    $reputation = $presentation['reputation'];
    $trackingKeywords = $presentation['tracking_keywords'];
    $identity = $presentation['identity_verification'];
    $profileFindings = $presentation['profile_findings'];
    $reviewsActivity = $presentation['reviews_activity'];
    $postActivity = $presentation['post_activity'];
    $aiVisibility = $presentation['ai_search_visibility'];
    $growthPlan = $presentation['growth_plan'];
    $growthOpportunities = $presentation['growth_opportunities'] ?? null;
    $connectedAudit = $report->audit_mode === 'connected';
    $connectionUuid = $connectedAudit ? ($report->connection?->uuid ?? null) : null;
    $keywordHighlights = $presentation['keyword_highlights'] ?? [];
    $score = $readiness['score'];
    $scoreColor = $score === null ? 'text-slate-700' : ($score < 60 ? 'text-red-600' : ($score <= 90 ? 'text-amber-600' : 'text-emerald-600'));
    $scoreHex = $score === null ? '#64748b' : ($score < 60 ? '#b91c1c' : ($score <= 90 ? '#92400e' : '#15803d'));
    $lvScore = $localVisibility['score'];
    $lvColor = $lvScore === null ? 'text-slate-700' : ($lvScore < 60 ? 'text-red-600' : ($lvScore <= 90 ? 'text-amber-600' : 'text-emerald-600'));
    $lvHex = $lvScore === null ? '#64748b' : ($lvScore < 60 ? '#b91c1c' : ($lvScore <= 90 ? '#92400e' : '#15803d'));
    $preparedCount = collect([
        filled(data_get($preparedWork, 'review_invitation.text')),
        filled(data_get($preparedWork, 'description.text')),
        filled(data_get($preparedWork, 'services')),
        filled(data_get($preparedWork, 'google_posts')),
        filled(data_get($preparedWork, 'photo_shot_list')),
    ])->filter()->count();
    $confirmationRequests = collect(data_get($preparedWork, 'confirmation_requests', []))->filter();
    $activateIsLink = $report->audit_mode === 'connected' && filled($activateUrl);
    $activateFormAction = $activateIsLink
        ? null
        : ($token ? route('prospect-reports.convert', ['token' => $token]) : route('free-audit.google.connect'));
    $hours = $presentation['opening_hours'];
    $thirtySecond = $presentation['thirty_second_summary'];
    $aiFeatures = $presentation['ai_manager_features'];
    $aiPrice = $presentation['ai_manager_price'];
    $trustStatement = $presentation['ai_manager_trust_statement'];
    $featureStatus = fn (string $status): array => match ($status) {
        'live' => ['label' => 'Available', 'class' => 'bg-emerald-100 text-emerald-800'],
        'partial' => ['label' => 'Partially available', 'class' => 'bg-amber-100 text-amber-800'],
        default => ['label' => 'Coming soon', 'class' => 'bg-slate-100 text-slate-600'],
    };
    $icon = fn (string $d, string $class = 'mr-2 inline h-5 w-5 shrink-0 align-[-3px] text-primary-600'): string =>
        '<svg class="'.$class.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="'.$d.'"/></svg>';
    $sectionIcon = fn (string $d): string => $icon($d, 'mr-2 inline h-5 w-5 shrink-0 align-[-3px] text-primary-600');
    $pin = 'M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0ZM19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z';
    $link = 'M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244';
    $phone = 'M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 0 0 2.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 0 1-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 0 0-1.091-.852H4.5A2.25 2.25 0 0 0 2.25 4.5v2.25Z';
    $clock = 'M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z';
    $star = 'M11.48 3.499a.562.562 0 0 1 1.04 0l2.125 5.111a.563.563 0 0 0 .475.345l5.518.442c.499.04.701.663.321.988l-4.204 3.602a.563.563 0 0 0-.182.557l1.285 5.385a.562.562 0 0 1-.84.61l-4.725-2.885a.562.562 0 0 0-.586 0L6.982 20.54a.562.562 0 0 1-.84-.61l1.285-5.386a.562.562 0 0 0-.182-.557l-4.204-3.602a.562.562 0 0 1 .321-.988l5.518-.442a.563.563 0 0 0 .475-.345L11.48 3.5Z';
    $chart = 'M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z';
    $magnify = 'm21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z';
    $map = 'M9 6.75V15m6-6v8.25m.503 3.498 4.875-2.437c.381-.19.622-.58.622-1.006V4.82c0-.836-.88-1.38-1.628-1.006l-3.869 1.934c-.317.159-.69.159-1.006 0L9.503 3.252a1.125 1.125 0 0 0-1.006 0L3.622 5.689C3.24 5.88 3 6.27 3 6.695V19.18c0 .836.88 1.38 1.628 1.006l3.869-1.934c.317-.159.69-.159 1.006 0l4.994 2.497c.317.158.69.158 1.006 0Z';
    $users = 'M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z';
    $check = 'M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z';
    $doc = 'M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z';
    $sparkle = 'M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09ZM18.259 8.715 18 9.75l-.259-1.035a3.375 3.375 0 0 0-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 0 0 2.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 0 0 2.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 0 0-2.456 2.456ZM16.894 20.567 16.5 21.75l-.394-1.183a2.25 2.25 0 0 0-1.423-1.423L13.5 18.75l1.183-.394a2.25 2.25 0 0 0 1.423-1.423l.394-1.183.394 1.183a2.25 2.25 0 0 0 1.423 1.423l1.183.394-1.183.394a2.25 2.25 0 0 0-1.423 1.423Z';
    $question = 'M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z';
    $info = 'm11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z';
    $download = 'M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3';
    $featureIconMap = [
        'easy_onboarding' => $doc,
        'google_profile_optimization' => $check,
        'category_optimization' => $pin,
        'service_optimization' => $doc,
        'keyword_research' => $magnify,
        'profile_guard' => $info,
        'google_maps_rankings' => $map,
        'competitor_monitoring' => $users,
        'service_suggestions' => $sparkle,
        'google_posts' => $doc,
        'ai_marketing_visuals' => $sparkle,
        'authentic_photo_requests' => $sparkle,
        'offers_and_events' => $clock,
        'automatic_review_replies' => $star,
        'negative_review_handling' => $star,
        'review_collection_page' => $star,
        'qr_code_print_kit' => $doc,
        'staff_reminders' => $clock,
        'monthly_report' => $chart,
        'sms_email_review_requests' => $phone,
        'crm_integrations' => $link,
        'ai_growth_social_manager' => $users,
    ];
    $priorityMap = [
        'search_relevance' => 0,
        'trust_reputation' => 1,
        'customer_decision' => 2,
        'customer_experience' => 3,
        'accuracy' => 4,
        'measurement' => 5,
    ];
    $sortedOpportunities = collect($presentation['opportunities']);
@endphp

<article class="mx-auto max-w-6xl space-y-8 overflow-x-hidden">
    <header class="border-b border-slate-200 pb-6">
        <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">{{ $t("Greplio growth audit") }}</p>
        <h1 class="mt-1 text-4xl font-bold leading-tight tracking-tight text-slate-950 sm:text-5xl">{{ $report->business_name }}</h1>
        <p class="mt-2 text-base text-slate-700">Report created {{ $presentation['freshness']['created_on'] }} · Evidence collected {{ $presentation['freshness']['evidence_range'] }} · {{ $report->audit_mode === 'connected' ? 'Connected audit (authorized Google data)' : 'Public audit (public data only)' }}</p>

        <div class="mt-5 flex flex-col gap-3 sm:flex-row">
            @if ($activateIsLink)
                <a href="{{ $activateUrl }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">{{ $t("Get started with Greplio") }}</a>
            @else
                <form method="POST" action="{{ $activateFormAction }}" class="m-0">
                    @csrf
                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700 sm:w-auto">{{ $t("Get started with Greplio") }}</button>
                </form>
            @endif
            @if ($pdfUrl)
                <a href="{{ $pdfUrl }}" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-slate-300 px-5 py-3 text-base font-semibold text-slate-900 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500">{!! $icon($download, 'inline h-5 w-5 text-slate-600') !!}{{ $t("Download PDF") }}</a>
            @endif
            <div x-data="{ copied: false }" class="relative">
                <button
                    type="button"
                    x-on:click="navigator.clipboard && navigator.clipboard.writeText(window.location.href).then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-slate-300 px-5 py-3 text-base font-semibold text-slate-900 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500"
                >
                    <span x-show="!copied">{!! $icon($link, 'inline h-5 w-5 text-slate-600') !!}{{ $t("Copy report link") }}</span>
                    <span x-show="copied" x-cloak>{{ $t("Link copied") }}</span>
                </button>
            </div>
        </div>
    </header>

    @if ($presentation['growth_summary'] ?? null)
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="growth-summary-heading" data-section="growth-summary">
            @include('prospects.partials.growth-summary', ['summary' => $presentation['growth_summary'], 'pdf' => false])
        </section>
    @else
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="thirty-second-heading" data-section="thirty-second">
            <h2 id="thirty-second-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($clock) !!}{{ $t("Your audit in 30 seconds") }}</h2>
            <p class="mt-3 text-base leading-7 text-slate-800">{{ $thirtySecond }}</p>
        </section>
    @endif

    @if ($growthOpportunities)
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="growth-opportunities-heading" data-section="growth-opportunities">
            <h2 id="growth-opportunities-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($sparkle) !!}{{ $t("Growth opportunities") }}</h2>
            <p class="mt-1 text-sm text-slate-600">{{ $t("What Greplio discovered, what it means for your business, and what should happen next.") }}</p>
            <div class="mt-4">
                @include('prospects.partials.growth-opportunities', ['growth' => $growthOpportunities, 'report' => $report, 'token' => $token, 'connected' => $connectedAudit, 'connectionUuid' => $connectionUuid])
            </div>
        </section>
    @endif

    @php
        $bandStyle = match ($readiness['band'] ?? 'unknown') {
            'good' => ['text-emerald-700', '#15803d', 'bg-emerald-50 border-emerald-200', 'Looking good'],
            'opportunity' => ['text-amber-700', '#b45309', 'bg-amber-50 border-amber-200', 'Improvement opportunity'],
            'critical' => ['text-red-700', '#b91c1c', 'bg-red-50 border-red-200', 'Issues needing attention'],
            default => ['text-slate-700', '#64748b', 'bg-slate-50 border-slate-200', 'Not enough evidence'],
        };
        $coveragePct = (int) round(($readiness['evidence_coverage'] ?? 0) * 100);
        // The opening summary already lists the priorities when there is one.
        $topPriorities = ($presentation['growth_summary'] ?? null) ? collect() : $sortedOpportunities->take(5);
        $ratingValue = data_get($report->business_snapshot, 'rating');
        $reviewValue = data_get($report->business_snapshot, 'review_count');
        $photoValue = data_get($report->business_snapshot, 'total_photos');
        $metricCards = [
            ['Google rating', is_numeric($ratingValue) ? number_format((float) $ratingValue, 1).' / 5' : 'Not available', 'Public Google rating'],
            ['Reviews', is_numeric($reviewValue) ? number_format((int) $reviewValue) : 'Not available', 'Total on Google'],
            ['Photos', is_numeric($photoValue) ? number_format((int) $photoValue) : 'Not available', 'Public photos observed'],
            ['Maps visibility', ($localVisibility['valid_observations'] ?? 0) > 0 ? $localVisibility['top_three_observations'].' of '.$localVisibility['valid_observations'] : 'Not measured', 'Sampled spots in the top three'],
        ];
    @endphp
    <section class="rounded-2xl border {{ $bandStyle[2] }} p-6 shadow-sm" aria-labelledby="health-heading" data-section="health">
        <h2 id="health-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($check) !!}{{ $t("Your Google Business health") }}</h2>
        <div class="mt-4 flex flex-col gap-5 sm:flex-row sm:items-center">
            @if ($readiness['score'] !== null)
                <div class="relative shrink-0" style="width: 8rem; height: 8rem;" role="img" aria-label="Profile health {{ $score }} out of 100">
                    <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                        <circle cx="60" cy="60" r="45" fill="none" stroke="#e2e8f0" stroke-width="10"></circle>
                        <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $bandStyle[1] }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - (int) round((($score ?? 0) / 100) * 282.74) }}"></circle>
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-4xl font-semibold {{ $bandStyle[0] }}">{{ $score }}</span>
                        <span class="text-sm font-semibold uppercase tracking-wide text-slate-600">/100</span>
                    </div>
                </div>
                <div class="min-w-0">
                    <p class="text-xl font-semibold {{ $bandStyle[0] }}">{{ $readiness['label'] }}</p>
                    <p class="mt-1 text-base leading-6 text-slate-800">{{ $t("This is Greplio’s profile health score. It combines how complete and useful your Google profile is with your reputation. It is not an official Google score and it does not predict rankings.") }}</p>
                    <p class="mt-1 text-base leading-6 text-slate-700">{{ $readiness['explanation'] }} {{ $t("Evidence coverage") }}: {{ $coveragePct }}%.</p>
                    <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-base text-slate-800">
                        @foreach ($readiness['components'] as $component)
                            <li>{{ $component['label'] }}: <strong>{{ $component['score'] === null ? $t('not observed') : $component['score'].'%' }}</strong></li>
                        @endforeach
                    </ul>
                </div>
            @else
                <p class="rounded-lg bg-slate-100 px-4 py-3 text-base font-medium text-slate-800">{{ $t("I do not have enough verified information for a reliable health score yet, so I am not showing a number.") }} {{ $t("Evidence coverage") }}: {{ $coveragePct }}%.</p>
            @endif
        </div>
        <dl class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ($metricCards as $card)
                <div class="rounded-xl border border-slate-200 bg-white p-3">
                    <dt class="text-sm text-slate-600">{{ $t($card[0]) }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-slate-950">{{ $card[1] }}</dd>
                    <dd class="text-sm text-slate-600">{{ $t($card[2]) }}</dd>
                </div>
            @endforeach
        </dl>
        @if ($topPriorities->isNotEmpty())
            <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Your top priorities") }}</h3>
            <ol class="mt-2 space-y-2 text-base leading-6 text-slate-800">
                @foreach ($topPriorities as $priority)
                    <li class="flex gap-2"><span aria-hidden="true" class="font-semibold text-primary-700">{{ $loop->iteration }}.</span><span>{{ $priority['title'] ?? '' }}</span></li>
                @endforeach
            </ol>
        @endif
        @if ($presentation['headline_limits'] !== [])
            <p class="mt-4 text-sm leading-6 text-slate-600"><span class="font-semibold">{{ $t("Measurement limits") }}:</span> {{ implode(' ', $presentation['headline_limits']) }}</p>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="inventory-heading" data-section="inventory">
        @include('prospects.partials.prepared-inventory', ['inventory' => $presentation['prepared_inventory'], 'pdf' => false])
    </section>

    @php
        $businessOverview = $presentation['business_overview'] ?? app(\App\Services\Prospects\ProspectReportPresentation::class)->businessOverview($report);
        $factStatus = fn (string $status): array => match ($status) {
            'confirmed_fact' => ['Confirmed', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
            'observed_evidence' => [$report->audit_mode === 'connected' ? 'From your profile' : 'From public listing', 'bg-sky-50 text-sky-700 ring-sky-200'],
            'hypothesis' => ['Likely, needs confirmation', 'bg-amber-50 text-amber-700 ring-amber-200'],
            default => ['Not confirmed', 'bg-slate-50 text-slate-600 ring-slate-200'],
        };
        $factIcon = fn (string $label): string => match ($label) {
            'Address', 'Category' => $pin,
            'Services and products' => $doc,
            'Business model' => $chart,
            'Who they serve' => $users,
            'What stands out' => $sparkle,
            'Website' => $link,
            'Telephone' => $phone,
            'Opening hours' => $clock,
            default => $info,
        };
    @endphp
    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="business-overview-heading" data-section="business-overview">
        <h2 id="business-overview-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($sparkle) !!}{{ $t("Business overview") }}</h2>
        <p class="mt-3 text-base leading-7 text-slate-800">{{ $businessOverview['lead'] }}</p>

        @if (($businessOverview['standout'] ?? null) !== null)
            <div class="mt-5 rounded-xl border border-primary-200 bg-primary-50 p-4">
                <h3 class="flex items-center text-lg font-semibold text-primary-950">{!! $icon($sparkle, 'mr-2 inline h-5 w-5 text-primary-700') !!}{{ $t("What stands out") }}</h3>
                <p class="mt-2 text-base leading-6 text-slate-800">{{ $businessOverview['standout'] }}</p>
            </div>
        @endif

        @if ($businessOverview['facts'] !== [])
            <dl class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2">
                @foreach ($businessOverview['facts'] as $fact)
                    @php [$factLabel, $factClass] = $factStatus($fact['status']); @endphp
                    <div class="min-w-0 rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                        <dt class="flex items-center text-sm font-semibold text-slate-600">{!! $icon($factIcon($fact['label']), 'mr-2 inline h-5 w-5 shrink-0 text-slate-400') !!}{{ $t($fact['label']) }}</dt>
                        <dd class="mt-2 break-words text-base font-medium text-slate-900">
                            <span class="break-words">{{ $fact['value'] }}</span>
                            <span class="mt-1 inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $factClass }}">{{ $t($factLabel) }}</span>
                        </dd>
                    </div>
                @endforeach
            </dl>
        @endif

        @if ($businessOverview['customer_reading'] !== [])
            <div class="mt-6 rounded-xl border border-slate-200 bg-slate-50 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("What customers likely consider") }}</h3>
                <ul class="mt-2 space-y-2 text-base leading-6 text-slate-800">
                    @foreach ($businessOverview['customer_reading'] as $reading)
                        <li class="flex gap-2"><span aria-hidden="true" class="font-semibold text-slate-500">{{ $t($reading['label']) }}:</span><span>{{ $t($reading['text']) }}</span></li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($businessOverview['uncertainties'] !== [])
            <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("What is still uncertain") }}</h3>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-base leading-6 text-slate-700">
                    @foreach ($businessOverview['uncertainties'] as $uncertainty)
                        <li>{{ $t($uncertainty) }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="identity-heading" data-section="identity">
        <h2 id="identity-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($check) !!}{{ $t("How I verified this business") }}</h2>
        <p class="mt-2 text-base leading-7 text-slate-800">
            {{ $t("This audit is for") }} <strong>{{ $identity['business_name'] }}</strong>{{ $identity['address'] !== '' ? ($presentation['market']['code'] === 'RO' ? ', la adresa ' : ' at ').$identity['address'] : '' }}{{ $t(". I confirmed the exact listing before measuring anything else.") }}
        </p>
        <dl class="mt-4 grid gap-3 sm:grid-cols-2">
            <div class="rounded-xl border border-slate-200 p-4">
                <dt class="text-sm font-semibold text-slate-600">{{ $t("Verification method") }}</dt>
                <dd class="mt-1 text-base font-semibold text-slate-900">{{ $identity['method_label'] }}</dd>
            </div>
            @if ($identity['place_id'] || $identity['cid'])
                <div class="rounded-xl border border-slate-200 p-4">
                    <dt class="text-sm font-semibold text-slate-600">{{ $t("Google identifier") }}</dt>
                    <dd class="mt-1 break-all text-base text-slate-900">{{ $identity['place_id'] ?: $identity['cid'] }}</dd>
                </div>
            @endif
            @if ($identity['latitude'] !== null && $identity['longitude'] !== null)
                <div class="rounded-xl border border-slate-200 p-4">
                    <dt class="text-sm font-semibold text-slate-600">{{ $t("Verified coordinates") }}</dt>
                    <dd class="mt-1 text-base text-slate-900">{{ number_format($identity['latitude'], 6) }}, {{ number_format($identity['longitude'], 6) }}</dd>
                </div>
            @endif
        </dl>
    </section>

    @php
        $informationalTopics = collect(data_get($report->search_demand, 'informational_topics', []));
    @endphp

    @if (($keywordHighlights['acquisition'] ?? []) !== [] || ($keywordHighlights['candidate_services'] ?? []) !== [])
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="search-demand-heading" data-section="search-demand">
            <h2 id="search-demand-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($magnify) !!}{{ $t("How customers find your business") }}</h2>
            <p class="mt-2 text-base text-slate-700">{{ $t("The searches that matter most for this business, based on what it actually offers and where customers are. Demand is shown only where a provider measured it. “Search demand not available” means unknown, not zero.") }}</p>

            @if (($keywordHighlights['acquisition'] ?? []) !== [])
                <div class="mt-5 grid gap-3 md:grid-cols-2">
                    @foreach ($keywordHighlights['acquisition'] as $keyword)
                        <div class="rounded-xl border border-slate-200 p-4">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <span class="font-semibold text-slate-950">{{ $keyword['keyword'] }}</span>
                                @if ($keyword['intent'] !== '' && $keyword['intent'] !== 'unknown')
                                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ ucfirst($keyword['intent']) }}</span>
                                @endif
                            </div>
                            <p class="mt-2 text-base leading-6 text-slate-700">{{ $keyword['meaning'] }}</p>
                            <div class="mt-3 flex flex-wrap gap-2 text-sm">
                                @if ($keyword['local_volume'] !== null)
                                    <span class="rounded-full bg-emerald-50 px-2.5 py-1 font-medium text-emerald-800">{{ number_format($keyword['local_volume']) }} {{ $t("in your city") }}</span>
                                @endif
                                @if ($keyword['national_volume'] !== null)
                                    <span class="rounded-full bg-slate-100 px-2.5 py-1 font-medium text-slate-700">{{ number_format($keyword['national_volume']) }} {{ $t("nationally") }}</span>
                                @endif
                                @if ($keyword['local_volume'] === null && $keyword['national_volume'] === null)
                                    <span class="rounded-full bg-slate-100 px-2.5 py-1 font-medium text-slate-600">{{ $t("Demand not available") }}</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            @if (($keywordHighlights['candidate_services'] ?? []) !== [])
                <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4">
                    <h3 class="text-base font-semibold text-amber-900">{{ $t("Offerings and venue types worth checking") }}</h3>
                    <p class="mt-1 text-sm text-amber-800">{{ $t("These are not confirmed offerings. I only act on them if the business confirms them.") }}</p>
                    <div class="mt-3 space-y-2">
                        @foreach ($keywordHighlights['candidate_services'] as $keyword)
                            <div class="rounded-lg bg-white p-3">
                                <span class="font-semibold text-slate-900">{{ $keyword['keyword'] }}</span>
                                <p class="mt-1 text-sm leading-6 text-slate-700">{{ $keyword['meaning'] }}</p>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($presentation['keyword_inventory']['rows'] !== [])
                <details class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <summary class="cursor-pointer font-semibold text-slate-900">{{ $t("Full keyword research") }}<span class="ml-2 text-sm font-normal text-slate-600">{{ count($presentation['keyword_inventory']['rows']) }} {{ $t("searches") }}</span></summary>
                    <div class="mt-4 overflow-x-auto rounded-lg bg-white">
                        <table class="min-w-full text-left text-base">
                            <thead class="hidden sm:table-header-group">
                                <tr class="border-b border-slate-200 text-sm text-slate-600">
                                    <th class="p-3 font-semibold">{{ $t("Search") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("What the customer wants") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("Monthly demand") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("Status") }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($presentation['keyword_inventory']['rows'] as $row)
                                    <tr class="block border-b border-slate-100 py-2 align-top sm:table-row sm:py-0">
                                        <th class="block px-1 py-1 font-medium text-slate-950 sm:table-cell sm:p-3">{{ $row['keyword'] }}<span class="block text-sm font-normal text-slate-600">{{ $t($row['kind']) }}</span></th>
                                        <td class="block px-1 py-1 text-slate-800 sm:table-cell sm:p-3">{{ $row['meaning'] !== '' ? $row['meaning'] : $t('Relevant to your category and area.') }}</td>
                                        <td class="block px-1 py-1 text-slate-800 sm:table-cell sm:p-3">
                                            <span class="text-sm text-slate-600 sm:hidden">{{ $t("Monthly demand") }}: </span>
                                            @if ($row['local_volume'] !== null)<span class="sm:block">{{ number_format($row['local_volume']) }} {{ $t("in your city") }}</span>@endif
                                            @if ($row['national_volume'] !== null)<span class="sm:block">{{ number_format($row['national_volume']) }} {{ $t("nationally") }}</span>@endif
                                            @if ($row['demand_note'])<span class="text-slate-600">{{ $t($row['demand_note']) }}</span>@endif
                                        </td>
                                        <td class="block px-1 py-1 text-slate-800 sm:table-cell sm:p-3">
                                            {{ $t($row['status']) }}
                                            @if ($row['measured'])
                                                <span class="block text-sm text-slate-600">{{ $t("Measured") }}: {{ $t("found at") }} {{ $row['measured']['found'] }}/{{ $row['measured']['valid'] }} · {{ $t("best position") }} {{ $row['measured']['best'] ?? '—' }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($presentation['keyword_inventory']['note'])
                        <p class="mt-3 text-sm text-slate-600">{{ $presentation['keyword_inventory']['note'] }}</p>
                    @endif
                    @if ($presentation['keyword_inventory']['selection_note'])
                        <p class="mt-3 text-sm text-slate-600">{{ $presentation['keyword_inventory']['selection_note'] }}</p>
                    @endif
                    @if ($presentation['keyword_inventory']['scanned'] !== [])
                        <p class="mt-3 text-sm text-slate-600">{{ $t("Exact searches measured on Google Maps") }}: {{ collect($presentation['keyword_inventory']['scanned'])->pluck('keyword')->implode(' · ') }}.</p>
                    @endif
                </details>
            @endif
        </section>
    @endif

    @if ($trackingKeywords !== [])
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="tracking-keywords-heading" data-section="tracking-keywords">
            <h2 id="tracking-keywords-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($magnify) !!}{{ $t("Tracking keywords") }}</h2>
            <p class="mt-2 text-base leading-7 text-slate-700">{{ count($trackingKeywords) === 1 ? $t("The search measured and tracked in this audit. It is one way customers look for a business like yours; the other wordings above are not measured yet.") : $t("Distinct customer-need terms chosen for ongoing visibility tracking, so each one measures a different customer need.") }}</p>
            <div class="mt-5 space-y-3">
                @foreach ($trackingKeywords as $trackingKeyword)
                    <div class="rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-slate-900">{{ $trackingKeyword['keyword'] }}</span>
                            @if (filled($trackingKeyword['intent']))
                                <span class="text-sm text-slate-600">{{ $trackingKeyword['intent'] }}</span>
                            @endif
                        </div>
                        <p class="mt-1 text-sm font-medium text-slate-700">{{ $t($trackingKeyword['status'] ?? 'Not measured') }}</p>
                        @if (filled($trackingKeyword['why']))
                            <p class="mt-1 text-base leading-6 text-slate-700">{{ $trackingKeyword['why'] }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if ($informationalTopics->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="informational-topics-heading" data-section="informational-topics">
            <h2 id="informational-topics-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($question) !!}{{ $t("Questions worth answering") }}</h2>
            <p class="mt-2 text-base text-slate-700">{{ $t("Common questions this business could answer to help customers choose them.") }}</p>
            <div class="mt-5 space-y-3">
                @foreach ($informationalTopics as $topic)
                    <div class="rounded-xl border border-slate-200 p-4">
                        <span class="font-semibold text-slate-900">{{ $topic['keyword'] }}</span>
                        @if (filled($topic['why_it_matters'] ?? null))
                            <p class="mt-1 text-base leading-6 text-slate-700">{{ $t($topic['why_it_matters']) }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="local-visibility-heading" data-section="local-visibility">
        <h2 id="local-visibility-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($chart) !!}{{ $t("Your local Google visibility") }}</h2>
        @if ($localVisibility['sufficient_evidence'])
            <div class="mt-5 flex flex-col items-start gap-6 sm:flex-row sm:items-center">
                <div class="relative shrink-0" style="width: 8.5rem; height: 8.5rem;" role="img" aria-label="Local visibility {{ $lvScore }} out of 100">
                    <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                        <circle cx="60" cy="60" r="45" fill="none" stroke="#e2e8f0" stroke-width="10"></circle>
                        <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $lvHex }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - (int) round((($lvScore ?? 0) / 100) * 282.74) }}"></circle>
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-5xl font-semibold leading-none {{ $lvColor }} sm:text-6xl">{{ $lvScore }}%</span>
                        <span class="mt-1 text-sm font-medium text-slate-600">{{ $t("top 3 sampled") }}</span>
                    </div>
                </div>
                <div class="min-w-0">
                    <p class="text-base leading-7 text-slate-800">{{ $localVisibility['top_three_observations'] }} {{ $t("of") }} {{ $localVisibility['valid_observations'] }} {{ $t("valid sampled searches showed this business in positions 1–3.") }}</p>
                    <dl class="mt-4 grid gap-3 sm:grid-cols-3">
                        <div class="rounded-xl border border-slate-200 p-3">
                            <dt class="text-sm text-slate-600">{{ $t("Average position where found") }}</dt>
                            <dd class="mt-1 text-2xl font-semibold text-slate-950">{{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }}</dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 p-3">
                            <dt class="text-sm text-slate-600">{{ $t("Best rank") }}</dt>
                            <dd class="mt-1 text-2xl font-semibold text-slate-950">{{ $localVisibility['best_position'] ?? '—' }}</dd>
                        </div>
                        <div class="rounded-xl border border-slate-200 p-3">
                            <dt class="text-sm text-slate-600">{{ $t("Top 10 coverage") }}</dt>
                            <dd class="mt-1 text-2xl font-semibold text-slate-950">{{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }}</dd>
                        </div>
                    </dl>
                </div>
            </div>
        @else
            <p class="mt-3 rounded-lg bg-slate-100 px-4 py-3 text-base font-medium text-slate-800">{{ $t("Not enough evidence for a reliable visibility score.") }}</p>
        @endif
        <p class="mt-4 text-sm leading-6 text-slate-600">{{ $localVisibility['disclaimer'] }}</p>
        @foreach (($presentation['measurement_history'] ?? []) as $scan)
            <p class="mt-2 text-sm text-slate-600">Earlier measurement: “{{ $scan['keyword'] ?? '' }}” from {{ $scan['valid'] }} valid points on {{ $scan['measured_on'] ?? '' }} (top 3 {{ $scan['top_three'] }}, top 10 {{ $scan['top_ten'] }}).</p>
        @endforeach
        @if ($presentation['keyword_inventory']['language_note'] ?? null)
            <p class="mt-2 text-base font-medium text-amber-800"><strong>Indicative measurement only:</strong> this scan did not use your market’s language. See the note under the maps.</p>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="ranking-heading" data-section="ranking">
        <h2 id="ranking-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($map) !!}{{ $t("Geographic rankings") }}</h2>
        @php
            $rankingNarrative = $presentation['ranking_narrative'] ?? ['summary' => null, 'investigations' => [], 'opportunities' => []];
            $perKeyword = $presentation['ranking_intelligence']['per_keyword'] ?? [];
            $offeringVisibility = $presentation['ranking_intelligence']['offering_visibility'] ?? ['offerings' => []];
            $rankingPatterns = $presentation['ranking_intelligence']['patterns'] ?? [];
            $scanProfile = $presentation['ranking_intelligence']['scan_profile'] ?? null;
        @endphp
        @if (filled($rankingNarrative['summary'] ?? null))
            <p class="mt-3 rounded-xl bg-slate-50 px-4 py-3 text-base leading-7 text-slate-800">{{ $rankingNarrative['summary'] }}</p>
            @if ($scanProfile)
                <p class="mt-2 text-sm text-slate-600">{{ $t("Scan design") }}: {{ $scanProfile['reason'] }} {{ $t("Search surface") }}: {{ $scanProfile['surface'] }}.</p>
            @endif
        @endif
        @if (($rankingNarrative['investigations'] ?? []) !== [])
            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4">
                <h3 class="text-base font-semibold text-amber-900">{{ $t("Worth investigating") }}</h3>
                <ul class="mt-2 space-y-1 text-sm text-amber-900">
                    @foreach ($rankingNarrative['investigations'] as $investigation)
                        <li>{{ $investigation['question'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if (($perKeyword ?? []) !== [])
            <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Visibility by customer search") }}</h3>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-left text-base">
                    <thead><tr class="border-b border-slate-200 text-sm text-slate-600"><th class="p-3 font-semibold">{{ $t("Search") }}</th><th class="p-3 font-semibold">{{ $t("Found") }}</th><th class="p-3 font-semibold">{{ $t("Top 3") }}</th><th class="p-3 font-semibold">{{ $t("Top 10") }}</th><th class="p-3 font-semibold">{{ $t("Best") }}</th><th class="p-3 font-semibold">{{ $t("Reading") }}</th></tr></thead>
                    <tbody>
                        @foreach ($perKeyword as $row)
                            <tr class="border-b border-slate-100">
                                <td class="p-3 font-medium">{{ $row['keyword'] }}</td>
                                <td class="p-3">{{ $row['found'] }}/{{ $row['valid_points'] }}@if ($row['found_share'] !== null) ({{ $row['found_share'] }}%)@endif</td>
                                <td class="p-3">{{ $row['top_three'] }}/{{ $row['valid_points'] }}@if ($row['top_three_share'] !== null) ({{ $row['top_three_share'] }}%)@endif</td>
                                <td class="p-3">{{ $row['top_ten'] }}/{{ $row['valid_points'] }}@if ($row['top_ten_share'] !== null) ({{ $row['top_ten_share'] }}%)@endif</td>
                                <td class="p-3">{{ $row['best_position'] ?? '—' }}</td>
                                <td class="p-3 text-sm">{{ $row['strength'] }}@if ($row['gap']) · {{ $row['gap'] }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if (($presentation['measurement_comparison'] ?? []) !== [])
            <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Comparable follow-up") }}</h3>
            @foreach ($presentation['measurement_comparison'] as $comparison)
                @if (! ($comparison['comparable'] ?? false))
                    <p class="mt-2 rounded-lg bg-slate-100 px-4 py-3 text-sm text-slate-700">{{ $t("The retained measurements for") }} “{{ $comparison['keyword'] ?? '' }}” {{ $t("used different scopes, so no before-and-after movement is shown.") }}</p>
                    @continue
                @endif
                <div class="mt-3 rounded-xl border border-slate-200 p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <span class="font-semibold text-slate-950">{{ $comparison['keyword'] }}</span>
                        @php $movement = $comparison['movement'] ?? []; @endphp
                        <span class="text-sm text-slate-600">{{ $t("Changed cells") }}: {{ $movement['changed_cells'] ?? 0 }} · {{ $t("Improved") }} {{ $movement['improved_cells'] ?? 0 }} · {{ $t("Declined") }} {{ $movement['declined_cells'] ?? 0 }} · {{ $t("Unchanged") }} {{ $movement['unchanged_cells'] ?? 0 }}</span>
                    </div>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <p class="text-sm text-slate-700">{{ $t("Before") }}: {{ $t("top 3") }} {{ $comparison['baseline']['top_three_observations'] ?? '—' }}/{{ $comparison['baseline']['valid_observations'] ?? '—' }}, {{ $t("top 10") }} {{ $comparison['baseline']['top_ten_observations'] ?? '—' }}/{{ $comparison['baseline']['valid_observations'] ?? '—' }}</p>
                        <p class="text-sm text-slate-700">{{ $t("After") }}: {{ $t("top 3") }} {{ $comparison['follow_up']['top_three_observations'] ?? '—' }}/{{ $comparison['follow_up']['valid_observations'] ?? '—' }}, {{ $t("top 10") }} {{ $comparison['follow_up']['top_ten_observations'] ?? '—' }}/{{ $comparison['follow_up']['valid_observations'] ?? '—' }}</p>
                    </div>
                </div>
            @endforeach
        @endif
        @if (($rankingPatterns ?? []) !== [])
            <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("What the sampled area shows") }}</h3>
            <div class="mt-3 space-y-2">
                @foreach ($rankingPatterns as $pattern)
                    @if (($pattern['pattern'] ?? null) === 'insufficient_evidence')
                        @continue
                    @endif
                    <div class="rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-slate-950">{{ $pattern['keyword'] }}</span>
                            <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ $t("Sampled direction") }}</span>
                        </div>
                        <p class="mt-2 text-sm leading-6 text-slate-700">{{ $pattern['reading'] }}</p>
                        @if (is_numeric($pattern['found_share_gap_pp'] ?? null))
                            <p class="mt-1 text-sm text-slate-600">{{ $t("Found share, outer minus inner") }}: {{ $pattern['found_share_gap_pp'] > 0 ? '+' : '' }}{{ $pattern['found_share_gap_pp'] }} {{ $t("percentage points") }} · {{ $t("Top 3 share, outer minus inner") }}: {{ ($pattern['top_three_share_gap_pp'] ?? 0) > 0 ? '+' : '' }}{{ $pattern['top_three_share_gap_pp'] ?? 0 }} {{ $t("percentage points") }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
        @if (($offeringVisibility['offerings'] ?? []) !== [])
            <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Visibility by verified offering") }}</h3>
            @php
                $measuredOfferings = collect($offeringVisibility['offerings'])->where('measurement', 'measured')->values();
                $unmeasuredOfferings = collect($offeringVisibility['offerings'])->where('measurement', '!=', 'measured')->values();
            @endphp
            @if ($measuredOfferings->isNotEmpty())
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    @foreach ($measuredOfferings as $offering)
                        <div class="rounded-xl border border-slate-200 p-4">
                            <div class="flex items-start justify-between gap-2">
                                <span class="font-semibold text-slate-950">{{ $offering['offering'] }}</span>
                                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ $t(match ($offering['status'] ?? 'unmeasured') { 'strong' => 'Strong visibility', 'weak' => 'Weak visibility', 'potential' => 'Potential to improve', default => 'Not enough evidence' }) }}</span>
                            </div>
                            <p class="mt-2 text-sm text-slate-700">{{ $t("Found") }} {{ $offering['found'] }}/{{ $offering['valid_points'] }} · {{ $t("top 3") }} {{ $offering['top_three'] }}/{{ $offering['valid_points'] }} · {{ $t("top 10") }} {{ $offering['top_ten'] }}/{{ $offering['valid_points'] }}</p>
                        </div>
                    @endforeach
                </div>
            @endif
            @if ($unmeasuredOfferings->isNotEmpty())
                <details class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-slate-700">{{ $t("Offerings not measured yet") }} ({{ $unmeasuredOfferings->count() }})</summary>
                    <ul class="mt-3 grid gap-2 text-sm text-slate-700 sm:grid-cols-2">
                        @foreach ($unmeasuredOfferings as $offering)
                            <li class="rounded-lg border border-slate-200 bg-white px-3 py-2">
                                <span class="font-medium">{{ $offering['offering'] }}</span>
                                <span class="block text-slate-500">{{ ($offering['measurement'] ?? null) === 'not_measured' ? $t("Has a suitable search, not measured yet") : $t("No suitable search measured yet") }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-3 text-sm text-slate-600">{{ $t("Not measured is different from not visible. Greplio measures one area only when a relevant customer search exists.") }}</p>
                </details>
            @endif
        @endif
        @if (($offeringVisibility['candidate_offerings'] ?? []) !== [])
            <p class="mt-4 text-sm text-slate-600">{{ $t("Unconfirmed offerings from website or search signals are kept separate and are never treated as verified visibility.") }}</p>
            <ul class="mt-2 flex flex-wrap gap-2">
                @foreach ($offeringVisibility['candidate_offerings'] as $candidate)
                    <li class="rounded-full bg-slate-100 px-3 py-1 text-sm text-slate-700">{{ $candidate['offering'] }} · {{ $t("to confirm") }}</li>
                @endforeach
            </ul>
        @endif
        @php
            $heatmaps = collect(data_get($report->search_visibility, 'geographic', []))
                ->filter(fn ($scan) => filled(data_get($scan, 'points')))
                ->values();
            if ($heatmaps->isEmpty()) {
                $legacy = data_get($report->search_visibility, 'heatmap');
                $heatmaps = filled(data_get($legacy, 'points')) ? collect([$legacy]) : collect();
            }
        @endphp
        @if ($heatmaps->isNotEmpty())
            <p class="mt-5 text-sm font-semibold text-slate-700">{{ $t("Geographic visibility heatmaps (sampled, real coordinate observations)") }}</p>
            <div class="mt-3 space-y-5">
                @foreach ($heatmaps as $heatmap)
                    @php
                        $points = collect(data_get($heatmap, 'points'));
                        $heatmapGrid = data_get($heatmap, 'grid');
                        $gridLabel = is_numeric(data_get($heatmapGrid, 'columns')) && is_numeric(data_get($heatmapGrid, 'rows'))
                            ? data_get($heatmapGrid, 'columns').'×'.data_get($heatmapGrid, 'rows').' grid'
                            : 'sampled points';
                        $lngs = $points->pluck('lng')->filter(fn ($v) => is_numeric($v));
                        $lats = $points->pluck('lat')->filter(fn ($v) => is_numeric($v));
                        $lngMin = (float) $lngs->min();
                        $lngMax = (float) $lngs->max();
                        $latMin = (float) $lats->min();
                        $latMax = (float) $lats->max();
                        $lngSpan = max(0.0001, $lngMax - $lngMin);
                        $latSpan = max(0.0001, $latMax - $latMin);
                        $topThree = $points->filter(fn ($p) => ($p['status'] ?? null) !== 'provider_failure' && is_numeric($p['position'] ?? null) && $p['position'] <= 3)->count();
                        $unavailable = $points->where('status', 'provider_failure')->count();
                    @endphp
                    <div class="rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-slate-900">{{ data_get($heatmap, 'keyword') ?: 'Sampled search' }}</span>
                            <span class="text-sm text-slate-600">
                                {{ $gridLabel }} ·
                                @if ($unavailable === $points->count())
                                    temporarily unavailable
                                @else
                                    {{ $topThree }}/{{ $points->count() }} {{ $t("points in the top 3") }}
                                @endif
                            </span>
                        </div>
                        @php
$matrix = app(\App\Services\Prospects\ProspectReportPresentation::class)->heatmapMatrix((array) $heatmap, $presentation['market']['code'] === 'RO');
@endphp
                        @if ($matrix)
                            <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2 sm:items-start">
                                <div class="overflow-x-auto">
                                <table class="mx-auto border-separate border-spacing-1" role="img" aria-label="Geographic visibility grid for {{ data_get($heatmap, 'keyword') }}">
                                    <tbody>
                                        @foreach ($matrix['rows'] as $matrixRow)
                                            <tr>
                                                @foreach ($matrixRow as $cell)
                                                    <td title="{{ $cell['title'] }}" class="h-10 w-10 rounded-md border text-center text-sm font-semibold sm:h-11 sm:w-11 {{ $cell['center'] ? 'border-2 border-slate-900' : 'border-slate-200' }}" style="background: {{ $cell['bg'] }}; color: {{ $cell['fg'] }};">{{ $cell['label'] }}</td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                </div>
                                <dl class="space-y-1 text-base text-slate-800">
                                    <div class="flex justify-between gap-3"><dt>{{ $t("Valid measurements") }}</dt><dd class="font-semibold">{{ $matrix['valid'] }}/{{ $matrix['total'] }}</dd></div>
                                    @if ($matrix['valid'] > 0)
                                        <div class="flex justify-between gap-3"><dt>{{ $t("In the top 3") }}</dt><dd class="font-semibold">{{ $matrix['top_three'] }}/{{ $matrix['valid'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ $t("In the top 10") }}</dt><dd class="font-semibold">{{ $matrix['top_ten'] }}/{{ $matrix['valid'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ $t("Found at") }}</dt><dd class="font-semibold">{{ $matrix['found'] }}/{{ $matrix['valid'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ $t("Best position") }}</dt><dd class="font-semibold">{{ $matrix['best_position'] ?? '—' }}</dd></div>
                                        @if ($matrix['average_found'] !== null)
                                            <div class="flex justify-between gap-3"><dt>{{ $t("Average position where found") }}</dt><dd class="font-semibold">{{ $matrix['average_found'] }}</dd></div>
                                        @endif
                                    @endif
                                    @if ($matrix['unavailable'] > 0)
                                        <div class="flex justify-between gap-3"><dt>{{ $t("Not measured") }}</dt><dd class="font-semibold">{{ $matrix['unavailable'] }}</dd></div>
                                    @endif
                                    <ul class="space-y-1 pt-2" aria-label="{{ $t('Map colour key') }}">
                                        @foreach ($presentation['heatmap_legend'] as $swatch)
                                            <li class="flex items-center gap-2 text-sm text-slate-700"><span class="inline-flex h-6 w-9 shrink-0 items-center justify-center rounded border border-slate-300 text-xs font-semibold" style="background: {{ $swatch['bg'] }}; color: {{ $swatch['fg'] }}">{{ $swatch['sample'] }}</span><span>{{ $t($swatch['label']) }}</span></li>
                                        @endforeach
                                    </ul>
                                    <p class="pt-1 text-base text-slate-800">{{ $matrix['interpretation'] }}</p>
                                    <p class="pt-1 text-sm text-slate-600">{{ $t("North is at the top; the outlined cell is your business location. Measured") }} {{ \Illuminate\Support\Carbon::parse((string) data_get($heatmap, 'observed_at', now()))->format('M j, Y') }}{{ $matrix['extent'] ? ' · area about '.$matrix['extent'] : '' }}{{ $matrix['spacing'] ? ' · '.$matrix['spacing'] : '' }}.</p>
                                </dl>
                            </div>
                        @else
                        <div class="mt-3 overflow-x-auto">
                            <svg viewBox="0 0 340 200" class="w-full rounded-xl border border-slate-200" role="img" aria-label="Sampled geographic visibility map for {{ data_get($heatmap, 'keyword') }}">
                                <rect width="340" height="200" fill="#f8fafc"></rect>
                                @foreach ($points as $point)
                                    @php
                                        $x = 24 + (($point['lng'] - $lngMin) / $lngSpan) * 292;
                                        $y = 170 - (($point['lat'] - $latMin) / $latSpan) * 140;
                                        $position = data_get($point, 'position');
                                        $dot = ($point['status'] ?? null) === 'provider_failure' ? '#b91c1c' : ($position !== null && $position <= 3 ? '#15803d' : ($position !== null && $position <= 10 ? '#92400e' : '#94a3b8'));
                                    @endphp
                                    <circle cx="{{ round($x, 1) }}" cy="{{ round($y, 1) }}" r="6" fill="{{ $dot }}" stroke="#fff" stroke-width="1.5">
                                        <title>{{ 'lat '.$point['lat'].', lng '.$point['lng'].' — '.($position !== null ? 'position '.$position : 'not observed') }}</title>
                                    </circle>
                                @endforeach
                            </svg>
                        </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <p class="mt-3 text-sm leading-6 text-slate-600"><span class="font-semibold">{{ $t("How to read the maps") }}:</span> {{ $t("Green = positions 1–3 (excellent visibility). Amber = positions 4–10 (good visibility). Dark grey = positions 11–") }}{{ $localVisibility['search_depth'] }} {{ $t("(limited visibility). Light grey") }} “{{ $localVisibility['search_depth'] }}+” {{ $t("= not found within the sampled top") }} {{ $localVisibility['search_depth'] }}, {{ $t("which is not a measured exact position. White “–” = not measured. Each cell is a real sampled Google Maps position, not a forecast.") }}</p>
            @if ($presentation['keyword_inventory']['language_note'] ?? null)
                <p class="mt-3 text-sm leading-6 font-semibold text-slate-800">{{ $presentation['keyword_inventory']['language_note'] }}</p>
            @endif
            @if ($presentation['area_leaders'] !== [])
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Who appears most in these Maps searches") }}</h3>
                <p class="mt-1 text-sm text-slate-600">{{ $t("Share of sampled points where each business appears in the Google Maps results. These are search-result competitors, which can differ from the same-category businesses compared below.") }}</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-left text-base">
                        <thead><tr class="border-b border-slate-200 text-sm text-slate-600"><th class="p-3 font-semibold">{{ $t("Business") }}</th><th>Google category</th><th class="p-3 font-semibold">{{ $t("Rating") }}</th><th class="p-3 font-semibold">{{ $t("Reviews") }}</th><th class="p-3 font-semibold">{{ $t("Top 3") }}</th><th class="p-3 font-semibold">{{ $t("Top 10") }}</th></tr></thead>
                        <tbody>
                            @if ($presentation['area_target'])
                                <tr class="border-b border-slate-100 bg-primary-50/60"><td class="p-3 font-semibold">{{ $presentation['area_target']['name'] }} ({{ $t("you") }})</td><td>{{ $presentation['area_target']['category'] }}</td><td class="p-3">{{ $presentation['area_target']['rating'] ?? '—' }}</td><td class="p-3">{{ $presentation['area_target']['review_count'] ?? '—' }}</td><td class="p-3">{{ $presentation['area_target']['top_three'] }} ({{ $presentation['area_target']['top_three_share'] }}%)</td><td class="p-3">{{ $presentation['area_target']['top_ten'] }} ({{ $presentation['area_target']['top_ten_share'] }}%)</td></tr>
                            @endif
                            @foreach ($presentation['area_leaders'] as $leader)
                                <tr class="border-b border-slate-100"><td class="p-3 font-medium">{{ $leader['name'] }}<span class="block text-sm font-normal text-slate-600">{{ $leader['relevance'] }}</span></td><td>{{ $leader['category'] }}</td><td class="p-3">{{ $leader['rating'] ?? '—' }}</td><td class="p-3">{{ $leader['review_count'] ?? '—' }}</td><td class="p-3">{{ $leader['top_three'] }} ({{ $leader['top_three_share'] }}%)</td><td class="p-3">{{ $leader['top_ten'] }} ({{ $leader['top_ten_share'] }}%)</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                <p class="muted">Appearing in the same search does not show that these businesses compete for the same customers: I have not collected what they offer.</p>
                </div>
            @endif
        @endif
        @if ($presentation['earlier_scans'] !== [])
            <h3 class="mt-4 text-lg font-semibold text-slate-950">{{ $t("Earlier measurements of other searches") }}</h3>
            <p class="mt-1 text-sm text-slate-600">{{ $t("Different search wording, shown for reference only. They are not combined with the current measurement and do not show a ranking change.") }}</p>
            <ul class="mt-2 space-y-1 text-base text-slate-800">
                @foreach ($presentation['earlier_scans'] as $scan)
                    <li>{{ $scan['keyword'] }} ({{ $scan['measured_on'] }}): {{ $t("found at") }} {{ $scan['found'] }}/{{ $scan['valid'] }}, {{ $t("top three at") }} {{ $scan['top_three'] }}</li>
                @endforeach
            </ul>
        @endif
        @if (filled(data_get($report->search_visibility, 'queries')))
            <p class="mt-5 text-base text-slate-700">{{ $t("Single-point checks: one search each from your own location. They are not comparable with the grid measurements.") }}</p>
            <ul class="mt-4 space-y-2">
                @foreach (data_get($report->search_visibility, 'queries') as $query)
                    <li class="rounded-xl border border-slate-200 p-4 text-base">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-slate-900">{{ $query['query'] }}</span>
                            @if (($query['status'] ?? null) === 'provider_failure')
                                <span class="text-slate-500">{{ $t("Not available right now") }}</span>
                            @elseif (is_numeric($query['position'] ?? null))
                                <span class="font-semibold {{ $query['position'] <= 3 ? 'text-emerald-700' : ($query['position'] <= 10 ? 'text-amber-700' : 'text-slate-700') }}">{{ $t("Position") }} {{ $query['position'] }}</span>
                            @else
                                <span class="text-slate-500">{{ $t("Not observed in sampled results") }}</span>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @elseif ($heatmaps->isEmpty())
            <p class="mt-3 rounded-lg bg-slate-100 px-4 py-3 text-base font-medium text-slate-800">{{ $t("No sampled geographic ranking data was available for this audit.") }}</p>
        @endif
    </section>

    @if ($competitorRows || ($competitorIntelligence['summary'] ?? null))
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="competitors-heading" data-section="competitors">
            <h2 id="competitors-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($users) !!}{{ $t("Competitors and service gaps") }}</h2>

            @if (filled($competitorIntelligence['summary'] ?? null))
                <p class="mt-3 rounded-xl bg-slate-50 px-4 py-3 text-base leading-7 text-slate-800">{{ $competitorIntelligence['summary'] }}</p>
            @endif

            @php
                $directCompetitors = $competitorIntelligence['direct'] ?? [];
                $serviceCompetitors = $competitorIntelligence['service_specific'] ?? [];
                $offeringSpecificCompetitors = array_values(array_filter($serviceCompetitors, fn ($row) => ($row['relevance'] ?? null) === 'offering_specific'));
                $broaderAlternatives = array_values(array_filter($serviceCompetitors, fn ($row) => ($row['relevance'] ?? null) === 'indirect'));
                $searchCompetitors = $competitorIntelligence['search_result'] ?? [];
                $branchCompetitors = $competitorIntelligence['branches'] ?? [];
                $internalListings = $competitorIntelligence['internal'] ?? [];
                $coLocatedListings = $competitorIntelligence['co_located'] ?? [];
                $otherListings = [...$internalListings, ...$coLocatedListings, ...$branchCompetitors];
                $serviceGaps = $competitorIntelligence['gaps'] ?? [];
                $gapOpportunities = $competitorIntelligence['gap_opportunities'] ?? [];
                $unmeasuredOfferings = $competitorIntelligence['unmeasured_offerings'] ?? [];
                $keywordComparisons = $competitorIntelligence['keyword_comparisons'] ?? [];
                $profileComparisons = $competitorIntelligence['profile_comparisons'] ?? [];
                $competitorInvestigations = $competitorIntelligence['investigations'] ?? [];
                $relationshipBadge = fn ($relationship, $ownership = '', $belongsTo = null) => match ($relationship) {
                    'internal' => $ownership === 'internal_competitor'
                        ? $t('Part of').' '.($belongsTo ?: $t('a listed competitor'))
                        : ($ownership === 'internal_self' ? $t('Part of this business') : $t('Internal listing')),
                    'direct' => $t('Direct competitor'),
                    'service_specific' => (($competitor['relevance'] ?? '') === 'indirect')
                        ? $t('Indirect competitor')
                        : $t('Offering-specific competitor'),
                    'branch' => $t('Another location of this business'),
                    'co_located' => $t('Same address · relationship unconfirmed'),
                    default => $t('Search-result appearance · not a confirmed competitor'),
                };
            @endphp

            <div class="mt-4 flex flex-wrap gap-2">
                <span class="rounded-full bg-primary-50 px-3 py-1 text-sm font-medium text-primary-800">{{ $t("Direct competitors") }}: {{ count($directCompetitors) }}</span>
                <span class="rounded-full bg-amber-50 px-3 py-1 text-sm font-medium text-amber-800">{{ $t("Offering-specific competitors") }}: {{ count($offeringSpecificCompetitors) }}</span>
                @if ($broaderAlternatives)
                    <span class="rounded-full bg-orange-50 px-3 py-1 text-sm font-medium text-orange-800">{{ $t("Broader alternatives") }}: {{ count($broaderAlternatives) }}</span>
                @endif
                <span class="rounded-full bg-slate-100 px-3 py-1 text-sm font-medium text-slate-700">{{ $t("Not confirmed as competitors") }}: {{ count($searchCompetitors) }}</span>
                @if ($branchCompetitors)
                    <span class="rounded-full bg-sky-50 px-3 py-1 text-sm font-medium text-sky-800">{{ $t("Other locations of this business") }}: {{ count($branchCompetitors) }}</span>
                @endif
                @if ($internalListings)
                    <span class="rounded-full bg-emerald-50 px-3 py-1 text-sm font-medium text-emerald-800">{{ $t("Part of this business") }}: {{ count($internalListings) }}</span>
                @endif
            </div>

            @if ($gapOpportunities)
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Highest-priority opportunities") }}</h3>
                <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                    @foreach (array_slice($gapOpportunities, 0, 4) as $opportunity)
                        <div class="rounded-xl border border-primary-100 bg-primary-50/50 p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-slate-950">{{ $opportunity['offering'] }}</p>
                                    <p class="mt-1 text-sm text-slate-600">{{ $opportunity['strongest_keyword'] ?? null }}</p>
                                </div>
                                @if (is_numeric($opportunity['target_top_three_share'] ?? null) && is_numeric($opportunity['competitor_top_three_share'] ?? null))
                                    <div class="text-right">
                                        <p class="text-2xl font-semibold text-primary-700">{{ $opportunity['target_top_three_share'] }}%</p>
                                        <p class="text-xs text-slate-500">{{ $t("you vs") }} {{ $opportunity['competitor_top_three_share'] }}%</p>
                                    </div>
                                @endif
                            </div>
                            <p class="mt-2 text-sm leading-6 text-slate-700">{{ $opportunity['action'] ?? null }}</p>
                        </div>
                    @endforeach
                </div>
            @endif

            @if (filled($competitorIntelligence['strengths'] ?? null))
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("What is already working") }}</h3>
                <ul class="mt-3 space-y-2 text-base leading-7 text-slate-800">
                    @foreach (array_slice($competitorIntelligence['strengths'], 0, 4) as $strength)
                        <li class="flex gap-2"><span class="text-primary-600">✓</span><span>{{ $strength }}</span></li>
                    @endforeach
                </ul>
            @endif

            @if ($profileComparisons)
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Strongest competitive differences") }}</h3>
                <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                    @foreach ($profileComparisons as $comparison)
                        <div class="rounded-xl border border-slate-200 p-4">
                            <div class="flex items-start justify-between gap-2">
                                <span class="font-semibold text-slate-950">{{ $comparison['name'] }}</span>
                                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ $relationshipBadge($comparison['relationship'] ?? 'direct', $comparison['ownership'] ?? '', $comparison['belongs_to_name'] ?? null) }}</span>
                            </div>
                            @if (filled($comparison['relevance_reason'] ?? null))
                                <p class="mt-2 text-sm leading-6 text-slate-700">{{ $comparison['relevance_reason'] }}</p>
                            @endif
                            @if ($comparison['differences'])
                                <ul class="mt-3 space-y-2 text-sm leading-6 text-slate-700">
                                    @foreach (array_slice($comparison['differences'], 0, 4) as $difference)
                                        <li>{{ $difference['reading'] }}</li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="mt-2 text-sm text-slate-600">{{ $t("No material public-profile difference was observed.") }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
                <p class="mt-2 text-sm text-slate-600">{{ $t("These are observed differences, not proof that any one field causes a ranking difference.") }}</p>
            @endif

            @if ($directCompetitors || $serviceCompetitors)
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Competitors we identified, and why") }}</h3>
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    @foreach ([...$directCompetitors, ...$serviceCompetitors] as $competitor)
                        <div class="rounded-xl border border-slate-200 p-4">
                            <div class="flex items-start justify-between gap-2">
                                <span class="font-semibold text-slate-950">{{ $competitor['name'] }}</span>
                                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ $relationshipBadge($competitor['relationship'] ?? 'direct', $competitor['ownership'] ?? '', $competitor['belongs_to_name'] ?? null) }}</span>
                            </div>
                            @if (filled($competitor['competitor_branch_group'] ?? null))
                                <p class="mt-1 text-xs font-medium text-slate-500">{{ $t("Another location of this competitor") }}</p>
                            @elseif (filled($competitor['belongs_to_name'] ?? null))
                                <p class="mt-1 text-xs font-medium text-slate-500">{{ $t("Part of") }} {{ $competitor['belongs_to_name'] }}</p>
                            @endif
                            @if (filled($competitor['relevance_reason'] ?? null))
                                <p class="mt-2 text-sm leading-6 text-slate-700">{{ $competitor['relevance_reason'] }}</p>
                            @endif
                            <p class="mt-2 text-sm text-slate-700">
                                {{ implode(' · ', array_filter([
                                    $competitor['rating'] !== null ? $t('Rating').' '.number_format((float) $competitor['rating'], 1) : null,
                                    $competitor['review_count'] !== null ? number_format((int) $competitor['review_count']).' '.$t('reviews') : null,
                                    ($competitor['top_three_cells'] ?? 0) > 0 ? $t('top 3 in').' '.$competitor['top_three_cells'].' '.$t('sampled cells') : null,
                                    filled($competitor['address'] ?? null) ? $competitor['address'] : null,
                                ])) }}
                            </p>
                            @if (filled($competitor['website'] ?? null))
                                <p class="mt-1 text-sm text-slate-600">{{ $t("Website") }}: {{ $competitor['website'] }}</p>
                            @endif
                            @if (($competitor['profile_status'] ?? null) === 'observed' && is_array($competitor['profile'] ?? null))
                                <p class="mt-2 text-sm text-slate-600">
                                    {{ $t("Public profile") }}: {{ implode(' · ', array_filter([
                                        filled($competitor['profile']['description_present'] ?? null) ? $t('description') : null,
                                        filled($competitor['profile']['website_present'] ?? null) ? $t('website') : null,
                                        filled($competitor['profile']['hours_present'] ?? null) ? $t('hours') : null,
                                        ($competitor['profile']['total_photos'] ?? null) !== null ? number_format((int) $competitor['profile']['total_photos']).' '.$t('photos') : null,
                                    ])) }}
                                </p>
                                @php
                                    $competitorServices = collect($competitor['profile']['services'] ?? [])
                                        ->map(fn ($service) => is_array($service) ? ($service['title'] ?? $service['name'] ?? '') : $service)
                                        ->filter()
                                        ->take(5)
                                        ->all();
                                @endphp
                                @if ($competitorServices !== [])
                                    <p class="mt-1 text-sm text-slate-600">{{ $t("Visible services") }}: {{ implode(', ', $competitorServices) }}</p>
                                @endif
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($keywordComparisons)
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Competitive searches, side by side") }}</h3>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-left text-base">
                        <thead><tr class="border-b border-slate-200 text-sm text-slate-600">
                            <th class="p-3 font-semibold">{{ $t("Search") }}</th>
                            <th class="p-3 font-semibold">{{ $t("Your top-3") }}</th>
                            <th class="p-3 font-semibold">{{ $t("Leading competitors (top-3 share)") }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($keywordComparisons as $comparison)
                                <tr class="border-b border-slate-100">
                                    <td class="p-3 font-medium">{{ $comparison['keyword'] }}@if ($comparison['branded'])<span class="block text-xs font-normal text-slate-500">{{ $t("Brand search") }}</span>@endif</td>
                                    <td class="p-3">
                                        <span class="text-xl font-semibold text-primary-700">{{ is_numeric($comparison['target']['top_three_share'] ?? null) ? $comparison['target']['top_three_share'].'%' : '—' }}</span>
                                    </td>
                                    <td class="p-3">
                                        @forelse ($comparison['leading_competitors'] ?? [] as $leader)
                                            <span class="block">{{ $leader['name'] }} · <strong>{{ is_numeric($leader['top_three_share'] ?? null) ? $leader['top_three_share'].'%' : '—' }}</strong></span>
                                        @empty
                                            <span class="text-slate-500">{{ $t("No relevant competitor measured") }}</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-sm text-slate-600">{{ $t("Percentages are the share of valid sampled points where each business appeared in the top three. The audited business and every listed competitor were measured on the same sampled coordinate grid.") }}</p>
            @endif

            @if ($unmeasuredOfferings)
                <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm leading-6 text-slate-700">
                    <p class="font-semibold text-slate-900">{{ $t("Offerings not yet measured") }}</p>
                    <p class="mt-1">{{ implode(', ', array_column($unmeasuredOfferings, 'offering')) }}. {{ $t("These confirmed offerings were not linked to a scanned search, so no visibility gap is claimed for them.") }}</p>
                </div>
            @endif

            @if ($serviceGaps)
                <h3 class="mt-6 text-lg font-semibold text-slate-950">{{ $t("Where a competitor appeared more often") }}</h3>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-left text-base">
                        <thead><tr class="border-b border-slate-200 text-sm text-slate-600"><th class="p-3 font-semibold">{{ $t("Offering") }}</th><th class="p-3 font-semibold">{{ $t("Search") }}</th><th class="p-3 font-semibold">{{ $t("Competitor") }}</th><th class="p-3 font-semibold">{{ $t("You / them in top 3") }}</th></tr></thead>
                        <tbody>
                            @foreach ($serviceGaps as $gap)
                                <tr class="border-b border-slate-100">
                                    <td class="p-3 font-medium">{{ $gap['offering'] }}</td>
                                    <td class="p-3">{{ $gap['keyword'] }}</td>
                                    <td class="p-3">{{ $gap['competitor'] }}</td>
                                    <td class="p-3">{{ $gap['target_top_three_share'] }}% / {{ $gap['competitor_top_three_share'] }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-sm text-slate-600">{{ $t("These are sampled search observations, not proof that one business causes the other's position.") }}</p>
            @endif

            @if ($searchCompetitors)
                <details class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-slate-700">{{ $t("Search-result appearances not confirmed as competitors") }} ({{ count($searchCompetitors) }})</summary>
                    <p class="mt-2 text-sm text-slate-600">{{ $t("These listings appeared in the sampled Google Maps results, but I do not have enough evidence to call them competitors of your business.") }}</p>
                    <p class="mt-1 text-sm text-slate-600">{{ $t("Greplio keeps reviewing these automatically. You do not need to classify them, but you can correct any listing from your dashboard.") }}</p>
                    <div class="mt-3 grid gap-3 md:grid-cols-2">
                        @foreach ($searchCompetitors as $listing)
                            <div class="rounded-xl border border-slate-200 bg-white p-4">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="font-semibold text-slate-950">{{ $listing['name'] }}</span>
                                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ $relationshipBadge('search_result', $listing['ownership'] ?? '', $listing['belongs_to_name'] ?? null) }}</span>
                                </div>
                                <p class="mt-2 text-sm text-slate-600">{{ implode(' · ', array_filter([$listing['category'] ?? null, $listing['address'] ?? null])) }}</p>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif

            @if ($internalListings || $coLocatedListings || $branchCompetitors)
                <details class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-slate-700">{{ $t("Other listings found in the same searches") }}</summary>
                    <div class="mt-3 grid gap-3 md:grid-cols-2">
                        @foreach ($otherListings as $listing)
                            <div class="rounded-xl border border-slate-200 bg-white p-4">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="font-semibold text-slate-950">{{ $listing['name'] }}</span>
                                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600">{{ $relationshipBadge($listing['relationship'] ?? 'search_result', $listing['ownership'] ?? '', $listing['belongs_to_name'] ?? null) }}</span>
                                </div>
                                <p class="mt-2 text-sm text-slate-600">{{ implode(' · ', array_filter([$listing['address'] ?? null, $listing['category'] ?? null])) }}</p>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif

            @if ($competitorInvestigations)
                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4">
                    <h3 class="text-base font-semibold text-amber-900">{{ $t("Worth investigating") }}</h3>
                    <ul class="mt-2 space-y-1 text-sm text-amber-900">
                        @foreach ($competitorInvestigations as $investigation)
                            <li>{{ $t("Check") }}: {{ $investigation['question'] }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @php
                $nextSteps = [];
                if ($unmeasuredOfferings) {
                    $nextSteps[] = $t('Measure visibility for these already-confirmed offerings before comparing them with competitors') . ': ' . implode(', ', array_column($unmeasuredOfferings, 'offering')) . '.';
                }
                if ($serviceGaps) {
                    $firstGap = $serviceGaps[0];
                    $nextSteps[] = $t('Focus on') . ' ' . $firstGap['offering'] . ' ' . $t('for') . ' "' . $firstGap['keyword'] . '", ' . $t('where') . ' ' . $firstGap['competitor'] . ' ' . $t('appeared top-3 in') . ' ' . $firstGap['competitor_top_three_share'] . '% ' . $t('of sampled points versus') . ' ' . $firstGap['target_top_three_share'] . '%.';
                }
                if ($profileComparisons) {
                    $nextSteps[] = $t('Add the profile fields competitors already show that are missing from yours, starting with description, website, phone and hours.');
                }
            @endphp
            @if ($nextSteps)
                <div class="mt-5 rounded-xl border border-primary-100 bg-primary-50/60 p-4">
                    <h3 class="text-base font-semibold text-primary-900">{{ $t("Suggested next steps") }}</h3>
                    <ul class="mt-2 space-y-1 text-sm leading-6 text-primary-900">
                        @foreach ($nextSteps as $step)
                            <li>{{ $step }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($competitorRows)
                <details class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-slate-700">{{ $t("Full business comparison") }}</summary>
                    <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200 bg-white">
                        <table class="min-w-full text-left text-base">
                            <thead>
                                <tr class="border-b border-slate-200 text-sm text-slate-600">
                                    <th class="p-3 font-semibold">{{ $t("Business") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("Rating") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("Reviews") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("Top-3 observations") }}</th>
                                    <th class="p-3 font-semibold">{{ $t("Top-10 observations") }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($competitorRows as $row)
                                    <tr class="border-b border-slate-100 {{ $row['is_subject'] ? 'bg-primary-50/60' : '' }}">
                                        <th class="p-3 font-medium text-slate-950">{{ $row['name'] }}@if ($row['relevance'])<span class="block text-sm font-normal text-slate-600">{{ implode(' · ', array_filter([$row['category'] ?? '', $row['relevance'], $row['distance'] ?? null])) }}</span>@endif</th>
                                        <td class="p-3 text-slate-800">{{ $row['rating'] ?? '—' }}</td>
                                        <td class="p-3 text-slate-800">{{ $row['review_count'] ?? '—' }}</td>
                                        <td class="p-3 text-slate-800">{{ (int) ($row['top_three_cells'] ?? 0) }} {{ $row['cell_denominator'] > 0 ? 'of '.$row['cell_denominator'] : '' }}</td>
                                        <td class="p-3 text-slate-800">{{ (int) ($row['top_ten_cells'] ?? 0) }} {{ $row['cell_denominator'] > 0 ? 'of '.$row['cell_denominator'] : '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-2 text-sm text-slate-600">{{ $presentation['relevance_note'] }}</p>
                    @if ($presentation['competitor_stats'])
                        <div class="mt-3 rounded-xl bg-white p-4 text-base leading-6 text-slate-800">
                            <p class="font-semibold text-slate-950">{{ $t("What this means for you") }}</p>
                            @foreach ($presentation['competitor_stats']['notes'] as $note)
                                <p class="mt-1">{{ $note }}</p>
                            @endforeach
                            <p class="mt-2 text-sm text-slate-600">{{ $presentation['competitor_stats']['scope'] }}</p>
                        </div>
                    @endif
                </details>
            @endif
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="profile-findings-heading" data-section="profile-findings">
        <h2 id="profile-findings-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($pin) !!}{{ $t("Complete profile analysis") }}</h2>
        <p class="mt-2 text-base leading-6 text-slate-700">{{ $t("Every part of your Google profile: what I could see, and what I need from you. Nothing here is guessed.") }}</p>

        @php
            $serviceInventory = $profileFindings['service_inventory'] ?? [];
            $confirmedServices = $serviceInventory['confirmed'] ?? [];
            $candidateServices = $serviceInventory['candidates'] ?? [];
            $profileOpportunities = $sortedOpportunities->filter(fn ($opportunity): bool => in_array($opportunity['field'] ?? '', ['business_description', 'primary_category', 'service_list', 'products', 'attributes', 'regular_hours', 'primary_phone', 'website', 'media'], true));
            $confirmedServiceNames = collect($confirmedServices)->map(fn ($service): string => mb_strtolower(trim((string) ($service['name'] ?? ''))))->filter()->all();
            $preparedServices = collect(data_get($preparedWork, 'services'))->filter(fn ($service): bool => ! in_array(mb_strtolower(trim((string) ($service['name'] ?? ''))), $confirmedServiceNames, true))->values();
            $preparedDescription = trim((string) data_get($preparedWork, 'description.text'));
            $currentDescription = trim((string) data_get($report->business_snapshot, 'description'));
            $descriptionDiffers = filled($preparedDescription) && mb_strtolower($preparedDescription) !== mb_strtolower($currentDescription);
            $preparedPrimaryCategory = trim((string) data_get($preparedWork, 'categories.primary'));
            $categoryDiffers = filled($preparedPrimaryCategory) && mb_strtolower($preparedPrimaryCategory) !== mb_strtolower(trim((string) $report->category));
            $hasPreparedChanges = $descriptionDiffers || $preparedServices->isNotEmpty() || $categoryDiffers;
        @endphp

        @if ($profileOpportunities->isNotEmpty())
            <div class="mt-5 rounded-xl border border-primary-100 bg-primary-50/50 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("What I recommend for your profile") }}</h3>
                <ul class="mt-3 space-y-3">
                    @foreach ($profileOpportunities->take(4) as $opportunity)
                        <li class="text-base leading-6 text-slate-800">
                            <span class="font-semibold text-slate-950">{{ $opportunity['title'] ?? '' }}</span>
                            <span class="text-slate-600">— {{ $opportunity['why_it_matters'] ?? '' }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($hasPreparedChanges)
            <div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50/50 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("Prepared profile changes") }}</h3>
                <ul class="mt-3 space-y-2 text-base leading-6 text-slate-800">
                    @if ($categoryDiffers)
                        <li><strong>{{ $t("Primary category") }}:</strong> {{ $preparedPrimaryCategory }}</li>
                    @endif
                    @if ($descriptionDiffers)
                        <li><strong>{{ $t("Business description") }}:</strong> {{ $preparedDescription }}</li>
                    @endif
                    @if ($preparedServices->isNotEmpty())
                        <li><strong>{{ $t("Services") }}:</strong> {{ $preparedServices->pluck('name')->filter()->implode(', ') }}</li>
                    @endif
                </ul>
                @if (filled(data_get($preparedWork, 'confirmation_requests')))
                    <p class="mt-3 text-sm font-medium text-slate-600">{{ $t("These prepared changes still need your approval before anything is published.") }}</p>
                @endif
            </div>
        @elseif ($confirmedServices !== [] || $candidateServices !== [])
            <p class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 text-base text-slate-800">{{ $t("No profile changes are ready yet: the visible profile information is already accounted for.") }}</p>
        @endif

        @if ($confirmedServices !== [] || $candidateServices !== [])
            <div class="mt-5 grid gap-4 md:grid-cols-2">
                @if ($confirmedServices !== [])
                    <div class="rounded-xl border border-slate-200 bg-white p-4">
                        <h3 class="text-lg font-semibold text-slate-950">{{ $t("Offerings I can already see") }}</h3>
                        <p class="mt-1 text-sm text-slate-600">{{ $t("Visible in the profile or confirmed from evidence I trust.") }}</p>
                        <ul class="mt-3 space-y-2">
                            @foreach (array_slice($confirmedServices, 0, 8) as $service)
                                <li class="flex items-start gap-2 text-base text-slate-800">
                                    <span aria-hidden="true" class="mt-1 text-emerald-700">✓</span>
                                    <span><strong>{{ $service['name'] }}</strong>@if (filled($service['description'] ?? null))<span class="block text-sm text-slate-600">{{ $service['description'] }}</span>@endif</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if ($candidateServices !== [])
                    <div class="rounded-xl border border-amber-200 bg-amber-50/50 p-4">
                        <h3 class="text-lg font-semibold text-slate-950">{{ $t("Offerings to confirm") }}</h3>
                        <p class="mt-1 text-sm text-slate-600">{{ $t("Suggested by your website or search signals, not yet confirmed as something you offer.") }}</p>
                        <ul class="mt-3 space-y-2">
                            @foreach (array_slice($candidateServices, 0, 8) as $service)
                                <li class="flex items-start gap-2 text-base text-slate-800">
                                    <span aria-hidden="true" class="mt-1 text-amber-700">?</span>
                                    <span><strong>{{ $service['name'] }}</strong>@if (filled($service['proposed_description'] ?? null))<span class="block text-sm text-slate-600">{{ $service['proposed_description'] }}</span>@endif</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif

        <dl class="mt-4 divide-y divide-slate-100">
            @foreach ($profileFindings['checklist'] as $row)
                <div class="grid gap-1 py-3 sm:grid-cols-[14rem_1fr_11rem] sm:items-start sm:gap-4">
                    <dt class="font-semibold text-slate-950">{{ $t($row['field']) }}</dt>
                    <dd class="min-w-0 break-words text-base text-slate-800">{{ $row['value'] ?? '—' }}@if ($row['owner_action'])<span class="block text-sm text-slate-600">{{ $t("Your part") }}: {{ $t($row['owner_action']) }}</span>@endif</dd>
                    <dd><span class="rounded-full px-2.5 py-1 text-sm font-semibold {{ $row['state'] === 'observed' ? 'bg-emerald-100 text-emerald-800' : (in_array($row['state'], ['confirmed_empty', 'not_found'], true) ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700') }}">{{ $t($row['label']) }}</span></dd>
                </div>
            @endforeach
        </dl>
        <ul class="mt-4 space-y-1 text-sm text-slate-600">
            @foreach ($profileFindings['checklist_legend'] as $item)
                <li><strong>{{ $t($item['label']) }}</strong>: {{ $t($item['meaning']) }}</li>
            @endforeach
        </ul>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="readiness-heading" data-section="readiness">
        <h2 id="readiness-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($check) !!}{{ $t("How your health score is built") }}</h2>
        <div class="mt-4 flex flex-col gap-5 sm:flex-row sm:items-center">
            @if ($readiness['score'] !== null)
                <div class="relative shrink-0" style="width: 7rem; height: 7rem;" role="img" aria-label="Profile optimization score {{ $score }} out of 100">
                    <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90">
                        <circle cx="60" cy="60" r="45" fill="none" stroke="#e2e8f0" stroke-width="10"></circle>
                        <circle cx="60" cy="60" r="45" fill="none" stroke="{{ $scoreHex }}" stroke-width="10" stroke-linecap="round" stroke-dasharray="282.74" stroke-dashoffset="{{ 282.74 - (int) round((($score ?? 0) / 100) * 282.74) }}"></circle>
                    </svg>
                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-3xl font-semibold {{ $scoreColor }}">{{ $score }}</span>
                        <span class="text-sm font-semibold uppercase tracking-wide text-slate-600">/100</span>
                    </div>
                </div>
                <div class="min-w-0">
                    <p class="text-lg font-semibold {{ $scoreColor }}">{{ $readiness['label'] }}</p>
                    <p class="mt-1 text-base leading-6 text-slate-700">{{ $readiness['explanation'] }}</p>
                </div>
            @else
                <p class="rounded-lg bg-slate-100 px-4 py-3 text-base font-medium text-slate-800">{{ $t("Not enough evidence for a profile optimization score.") }}</p>
            @endif
        </div>

        <div class="mt-5 space-y-3">
            @foreach ($readiness['components'] as $component)
                @php
                    $width = $component['score'] === null ? 0 : max(0, min(100, (int) $component['score']));
                    $componentBar = $component['score'] === null ? 'bg-slate-300' : ($component['score'] < 60 ? 'bg-red-600' : ($component['score'] <= 90 ? 'bg-amber-600' : 'bg-emerald-600'));
                @endphp
                <div class="rounded-xl border border-slate-200 p-4">
                    <div class="flex items-center justify-between gap-3">
                        <span class="font-semibold text-slate-950">{{ $component['label'] }}</span>
                        <span class="text-base font-semibold {{ $component['score'] === null ? 'text-slate-600' : 'text-slate-900' }}">{{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</span>
                    </div>
                    <div class="mt-2 h-2 rounded-full bg-slate-100">
                        <div class="h-2 rounded-full {{ $componentBar }}" style="width: {{ $width }}%"></div>
                    </div>
                    <p class="mt-2 text-sm leading-5 text-slate-600">{{ $component['explanation'] }}</p>
                </div>
            @endforeach
        </div>

        @if ($presentation['executive_summary']['strengths'] !== [])
            <div class="mt-5 border-t border-slate-100 pt-5">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("What's already working") }}</h3>
                <ul class="mt-3 space-y-2 text-base leading-6 text-slate-800">
                    @foreach ($presentation['executive_summary']['strengths'] as $strength)
                        <li class="flex gap-2"><span aria-hidden="true" class="font-semibold text-emerald-700">✓</span><span>{{ $t($strength) }}</span></li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="mt-5 border-t border-slate-100 pt-5">
            <h3 class="text-lg font-semibold text-slate-950">{{ $t("How the score is calculated") }}</h3>
            <ul class="mt-3 space-y-2 text-base leading-6 text-slate-800">
                @foreach ($readiness['methodology']['rows'] as $row)
                    <li><strong>{{ $row['label'] }}</strong> — {{ $row['assessed'] ? 'weight '.$row['weight_share_percent'].'% of the score' : 'left out (not observable)' }}. {{ $row['basis'] }}</li>
                @endforeach
            </ul>
            <p class="mt-3 text-base leading-6 text-slate-800">{{ $readiness['methodology']['aggregation'] }} {{ $readiness['methodology']['rounding'] }}</p>
            <p class="mt-2 text-base leading-6 text-slate-800">{{ $readiness['methodology']['coverage'] }}</p>
            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $readiness['methodology']['version_note'] }}</p>
        </div>

        <p class="mt-4 text-sm leading-6 text-slate-600">{{ $readiness['disclaimer'] }}</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="reputation-heading" data-section="reputation">
        <h2 id="reputation-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($star) !!}{{ $t("Reviews and reputation") }}</h2>
        <p class="mt-3 text-base text-slate-800">
            @if ($reputation['rating'] !== null && $reputation['review_count'] !== null)
                This business shows a Google rating of <strong>{{ $reputation['rating'] }} / 5</strong> {{ $t("across") }} <strong>{{ $reputation['review_count'] }}</strong> {{ $t("reviews.") }}
            @else
                {{ $t("Public rating and review information was not available for this audit.") }}
            @endif
        </p>

        @if ($reputation['distribution'] !== [])
            <div class="mt-5 rounded-xl border border-slate-200 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("Rating distribution") }}</h3>
                <div class="mt-3 space-y-2" role="list">
                    @foreach ($reputation['distribution'] as $row)
                        <div class="flex items-center gap-3 text-sm" role="listitem">
                            <span class="w-10 shrink-0 font-semibold text-slate-800">{{ $row['stars'] }} ★</span>
                            <div class="h-3 flex-1 rounded-full bg-slate-100"><div class="h-3 rounded-full {{ $row['stars'] >= 4 ? 'bg-emerald-600' : ($row['stars'] === 3 ? 'bg-amber-500' : 'bg-red-600') }}" style="width: {{ $row['percent'] }}%"></div></div>
                            <span class="w-24 shrink-0 text-right text-slate-800">{{ $row['count'] }} ({{ $row['percent'] }}%)</span>
                        </div>
                    @endforeach
                </div>
                <p class="mt-3 text-base leading-6 text-slate-800">{{ $reputation['positive_percent'] }}% {{ $t("of the") }} {{ $reputation['distribution_total'] }} {{ $t("ratings are 4 or 5 stars and") }} {{ $reputation['critical_percent'] }}% {{ $t("are 1 or 2 stars. This comes from the rating breakdown Google shows publicly.") }}</p>
            </div>
        @endif

        @if ($reviewsActivity['insights'])
            <div class="mt-5 rounded-xl border border-slate-200 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("What customers say") }}</h3>
                <p class="mt-1 text-sm text-slate-600">{{ $reviewsActivity['insights']['basis'] }}</p>
            <table>@foreach ($reviewsActivity['insights']['coverage'] as $row)<tr><td style="padding: 2px 16px 2px 0;">{{ $row['label'] }}</td><td style="padding: 2px 0;"><strong>{{ $row['value'] }}</strong></td></tr>@endforeach</table>
                <p class="mt-2 text-base text-slate-800"><strong>{{ $reviewsActivity['insights']['replies'] }}</strong> {{ $reviewsActivity['insights']['recent'] }}</p>
                @foreach (['positive' => 'What customers praise', 'complaints' => 'What customers criticise'] as $key => $title)
                    @if ($reviewsActivity['insights'][$key] !== [])
                        <h4 class="mt-4 font-semibold text-slate-950">{{ $t($title) }}</h4>
                        <ul class="mt-2 space-y-3">
                            @foreach ($reviewsActivity['insights'][$key] as $theme)
                                <li class="text-base leading-6 text-slate-800">
                                    <span class="font-semibold">{{ $theme['theme'] }}</span>
                                    <span class="text-sm text-slate-600">— {{ $theme['mentions'] === 1 ? $t('1 review (single mention)') : $theme['mentions'].' '.$t('reviews') }}@if ($theme['last_mentioned']), {{ $t("last mentioned") }} {{ $theme['last_mentioned'] }}@endif</span>
                                    @if ($theme['excerpt'])<span class="block text-sm text-slate-600">“{{ $theme['excerpt'] }}” ({{ $theme['excerpt_english'] }})</span>@endif
                                    @if ($theme['note'] ?? null)<span class="block text-sm font-semibold text-slate-700">{{ $theme['note'] }}</span>@endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endforeach
                @if ($reviewsActivity['insights']['recommendations'] !== [])
                    <h4 class="mt-4 font-semibold text-slate-950">{{ $t("What I recommend") }}</h4>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-base leading-6 text-slate-800">
                        @foreach ($reviewsActivity['insights']['recommendations'] as $recommendation)
                            <li>{{ $recommendation['action'] }}</li>
                        @endforeach
                    </ul>
                @endif
                @if ($reviewsActivity['insights']['reply_drafts'] !== [])
                    <h4 class="mt-4 font-semibold text-slate-950">{{ $t("Replies I prepared for you to review") }}</h4>
                    <p class="mt-1 text-sm text-slate-600">{{ $t("Illustrative drafts for real reviews that had no owner reply. Nothing has been published; edit anything before you use it.") }}</p>
                    <ul class="mt-2 space-y-4">
                        @foreach ($reviewsActivity['insights']['reply_drafts'] as $draft)
                            <li class="rounded-xl border border-slate-200 p-3 text-base leading-6 text-slate-800">
                                <span class="block text-sm text-slate-600">{{ $draft['rating'] !== null ? $draft['rating'].'★ ' : '' }}{{ $t(($draft['shortened'] ?? false) ? 'review excerpt' : 'review') }}@if ($draft['written_on']) · {{ $draft['written_on'] }}@endif: “{{ $draft['review_excerpt'] }}”</span>
                                @if ($draft['selected_because'] ?? '')<span class="block text-sm text-slate-600">Chosen as: {{ mb_strtolower($draft['selected_because']) }} without an owner reply.</span>@endif
                                <span class="mt-1 block">{{ $draft['reply'] }}</span>
                                @if ($draft['neutral'])<span class="mt-1 block text-sm text-slate-600">A deliberately neutral reply. Add only what you know to be true.</span>@endif
                                @if ($draft['reply_english'] !== '' && $draft['reply_english'] !== $draft['reply'])<span class="mt-1 block text-sm text-slate-600">{{ $t("In English:") }} {{ $draft['reply_english'] }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @elseif ($reviewsActivity['observed'])
            <div class="mt-5 rounded-xl border border-slate-200 p-4">
                <h3 class="text-lg font-semibold text-slate-950">{{ $t("Recent review activity") }}</h3>
                <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                    <div><dt class="font-semibold text-slate-600">{{ $t("Sampled recent reviews") }}</dt><dd class="mt-1 text-base font-semibold text-slate-900">{{ $reviewsActivity['sampled_count'] }}</dd></div>
                    <div><dt class="font-semibold text-slate-600">{{ $t("Latest observed review") }}</dt><dd class="mt-1 text-base font-semibold text-slate-900">{{ $reviewsActivity['latest_review_age_days'] === null ? '—' : $reviewsActivity['latest_review_age_days'].' days ago' }}</dd></div>
                    <div><dt class="font-semibold text-slate-600">{{ $t("Observed owner replies") }}</dt><dd class="mt-1 text-base font-semibold text-slate-900">{{ $reviewsActivity['observed_owner_replies'] }} {{ $t("of") }} {{ $reviewsActivity['sampled_count'] }}</dd></div>
                </dl>
                @if ($reviewsActivity['recent'] !== [])
                    <div class="mt-4 space-y-3">
                        @foreach ($reviewsActivity['recent'] as $recentReview)
                            <div class="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                <p class="text-sm text-slate-800">
                                    <span class="font-semibold">{{ $recentReview['rating'] !== null ? $recentReview['rating'].'★' : 'Review' }}</span>
                                    @if ($recentReview['date']) · {{ $recentReview['date'] }} @endif
                                </p>
                                <p class="mt-1 text-base leading-6 text-slate-800">“{{ $recentReview['text'] }}”</p>
                                @if (filled($recentReview['owner_reply']))
                                    <p class="mt-2 text-sm leading-5 text-slate-700"><strong>{{ $t("Owner reply:") }}</strong> “{{ $recentReview['owner_reply'] }}”</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @else
            <p class="mt-4 rounded-lg bg-slate-100 px-4 py-3 text-base text-slate-700">{{ $reviewsActivity['explanation'] }}</p>
        @endif

        @if ($reputation['review_growth_plan'] !== [])
            <h3 class="mt-5 text-lg font-semibold text-slate-950">{{ $t("A neutral way to grow reviews") }}</h3>
            <p class="mt-1 text-base leading-6 text-slate-700">{{ $t("Google requires review requests to be neutral and never to select customers by expected sentiment. Greplio follows that rule.") }}</p>
            <ol class="mt-3 list-decimal space-y-2 pl-5 text-base leading-6 text-slate-800">
                @foreach ($reputation['review_growth_plan'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="posts-heading" data-section="posts">
        <h2 id="posts-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($doc) !!}{{ $t("Posts and photos") }}</h2>
        @if ($postActivity['observed'])
            <p class="mt-3 text-base text-slate-800">{{ $t("I observed") }} <strong>{{ $postActivity['sampled_count'] }}</strong> {{ $postActivity['sampled_count'] === 1 ? $t("recent public post") : $t("recent public posts") }}{{ $postActivity['latest_post_age_days'] === null ? '' : ($presentation['market']['code'] === 'RO' ? ', cea mai recentă fiind de acum aproximativ '.$postActivity['latest_post_age_days'].($postActivity['latest_post_age_days'] === 1 ? ' zi' : ' zile') : ', the most recent about '.$postActivity['latest_post_age_days'].' day'.($postActivity['latest_post_age_days'] === 1 ? '' : 's').' ago') }}.</p>
            @if ($postActivity['recent'] !== [])
                <div class="mt-4 space-y-3">
                    @foreach ($postActivity['recent'] as $post)
                        <div class="rounded-lg border border-slate-100 bg-slate-50 p-3">
                            @if (filled($post['date'])) <p class="text-sm font-semibold text-slate-600">{{ $post['date'] }}</p> @endif
                            @if (filled($post['text'])) <p class="mt-1 text-base leading-6 text-slate-800">{{ $post['text'] }}</p> @endif
                        </div>
                    @endforeach
                </div>
            @endif
        @else
            <p class="mt-3 rounded-lg bg-slate-100 px-4 py-3 text-base text-slate-700">{{ $postActivity['limitations'][0] ?? 'No recent public posts were observed.' }}</p>
        @endif
        @if ($postActivity['total_photos'] !== null)
            <p class="mt-4 text-base text-slate-800">{{ $t("This profile shows") }} <strong>{{ $postActivity['total_photos'] }}</strong> {{ $postActivity['total_photos'] === 1 ? $t("public photo") : $t("public photos") }}{{ $t(", and the prepared photography shot list below shows which real photos would help most.") }} Their dates, subjects and quality were not assessed.</p>
        @endif
    
        @include('prospects.partials.content-plan', ['pdf' => false])
        @if ($presentation['content_ideas'] !== [])
            <h3 class="mt-4 text-lg font-semibold text-slate-950">Content ideas from your reviews</h3>
            <p class="mt-1 text-sm text-slate-600">These are topics, not written posts. Use only what is true today.</p>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-base text-slate-800">@foreach ($presentation['content_ideas'] as $idea)<li>{{ $idea }}</li>@endforeach</ul>
        @endif
</section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="ai-visibility-heading" data-section="ai-visibility">
        <h2 id="ai-visibility-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($sparkle) !!}{{ $t("AI search visibility") }}</h2>
        <p class="mt-3 text-base leading-7 text-slate-800">{{ $aiVisibility['statement'] }}</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="report-summary-heading" data-section="report-summary">
        <h2 id="report-summary-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($sparkle) !!}{{ $t("What I found") }}</h2>
        <p class="mt-4 text-base leading-7 text-slate-800">{{ $presentation['executive_summary']['lead'] }}</p>

        @if ($presentation['executive_summary']['strengths'] !== [])
            <h3 class="mt-5 text-lg font-semibold text-slate-950">{{ $t("What's already working well") }}</h3>
            <ul class="mt-2 space-y-2 text-base leading-6 text-slate-800">
                @foreach ($presentation['executive_summary']['strengths'] as $strength)
                    <li class="flex gap-2"><span aria-hidden="true" class="font-semibold text-emerald-700">✓</span><span>{{ $t($strength) }}</span></li>
                @endforeach
            </ul>
        @endif

        

        @if ($presentation['executive_summary']['uncertainties'] !== [])
            <h3 class="mt-5 text-lg font-semibold text-slate-950">{{ $t("What's still uncertain") }}</h3>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-base leading-6 text-slate-700">
                @foreach ($presentation['executive_summary']['uncertainties'] as $uncertainty)
                    <li>{{ $t($uncertainty) }}</li>
                @endforeach
            </ul>
        @endif

        <p class="mt-5 border-t border-slate-100 pt-4 text-base font-medium leading-7 text-slate-900">{{ $presentation['executive_summary']['next'] }}</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="opportunities-heading" data-section="opportunities">
        <h2 id="opportunities-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($sparkle) !!}{{ $t("Key recommendations") }}</h2>
        @forelse ($sortedOpportunities as $index => $opportunity)
            @php
                $isConfirmation = (bool) ($opportunity['requires_confirmation'] ?? false);
            @endphp
            <article class="mt-5 rounded-xl border border-slate-200 p-5">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-sm font-semibold text-slate-700">#{{ $index + 1 }}</span>
                    <span class="rounded-full px-2.5 py-1 text-sm font-semibold {{ $isConfirmation ? 'bg-amber-100 text-amber-800' : ($opportunity['badge'] === 'Prepared by Greplio' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-700') }}">{{ $t($opportunity['badge']) }}</span>
                </div>
                <h3 class="mt-3 text-xl font-semibold text-slate-950">{{ $t($opportunity['title']) }}</h3>
                <dl class="mt-4 space-y-3 text-base leading-6 text-slate-800">
                    <div><dt class="font-semibold text-slate-900">{{ $t("What I found") }}</dt><dd class="mt-1">{{ $t($opportunity['observed']) }}</dd></div>
                    <div><dt class="font-semibold text-slate-900">{{ $t("Why it matters") }}</dt><dd class="mt-1">{{ $t($opportunity['why_it_matters']) }}</dd></div>
                    @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
                        <div><dt class="font-semibold text-slate-900">{{ $t("What I prepared") }}</dt><dd class="mt-1">{{ $t($opportunity['improvement']) }}</dd></div>
                    @endif
                    <div><dt class="font-semibold text-slate-900">{{ $t("How Greplio helps") }}</dt><dd class="mt-1">{{ $t($opportunity['greplio_can_help'] ?? 'Greplio prepares and manages this with your approval.') }}</dd></div>
                </dl>
            </article>
        @empty
            <p class="mt-2 text-base text-slate-700">{{ $t("No substantial immediate weakness was verified, and Greplio will not invent one.") }}</p>
        @endforelse
    </section>

    @if ($preparedCount > 0)
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="prepared-heading" data-section="prepared">
            <h2 id="prepared-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($doc) !!}{{ $t("Prepared improvements") }}</h2>
            <p class="mt-2 text-base leading-6 text-slate-700">{{ $t("Draft material prepared from this audit. Nothing is published until you approve it.") }}</p>

            <div class="mt-5 space-y-4">
                @if (filled(data_get($preparedWork, 'description.text')))
                    <div class="rounded-xl border border-slate-200 p-4">
                        <h3 class="font-semibold text-slate-950">{{ $t("Business description") }}</h3>
                        <p class="mt-2 text-base leading-6 text-slate-800">{{ data_get($preparedWork, 'description.text') }}</p>
                        <p class="mt-2 text-sm font-semibold {{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'text-emerald-700' : 'text-amber-700' }}">{{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'Ready for approval' : 'Needs confirmation' }}</p>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'services')))
                    <div class="rounded-xl border border-slate-200 p-4">
                        <h3 class="font-semibold text-slate-950">{{ $t("Relevant services") }}</h3>
                        <ul class="mt-2 space-y-2 text-base text-slate-800">
                            @foreach (data_get($preparedWork, 'services') as $service)
                                <li>
                                    <strong>{{ $service['name'] }}</strong>
                                    @if (filled($service['description'] ?? null))
                                        — {{ $service['description'] }}
                                    @else
                                        <span class="text-amber-700">{{ $t("(needs confirmation)") }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'google_posts')))
                    <div class="rounded-xl border border-slate-200 p-4">
                        <h3 class="font-semibold text-slate-950">{{ $t("Proposed Google posts") }}</h3>
                        <ul class="mt-2 space-y-3 text-base text-slate-800">
                            @foreach (data_get($preparedWork, 'google_posts') as $post)
                                <li>
                                    <strong>{{ $post['title'] }}</strong>
                                    @if (($post['status'] ?? null) !== 'ready_for_approval') <span class="text-amber-700">{{ $t("(needs confirmation)") }}</span> @endif
                                    <br>{{ $post['body'] }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'review_invitation.text')))
                    <div class="rounded-xl border border-slate-200 p-4">
                        <h3 class="font-semibold text-slate-950">{{ $t("Neutral review invitation") }} <span class="text-sm font-normal text-slate-600">({{ data_get($preparedWork, 'review_invitation.language') }})</span></h3>
                        <p class="mt-1 text-sm font-semibold text-amber-700">{{ $t(data_get($preparedWork, 'review_invitation.status_label', 'Awaiting your verified review link')) }}</p>
                        <p class="mt-2 rounded-lg bg-slate-50 p-3 text-base leading-6 text-slate-800">{{ data_get($preparedWork, 'review_invitation.text') }}</p>
                        @if (data_get($preparedWork, 'review_invitation.language') !== 'English')
                            <p class="mt-2 text-sm text-slate-600">{{ $t("English meaning") }}: {{ data_get($preparedWork, 'review_invitation.english') }}</p>
                        @endif
                        <p class="mt-2 text-sm text-slate-600">{{ data_get($preparedWork, 'review_invitation.note') }}</p>
                    </div>
                @endif

                @if (filled(data_get($preparedWork, 'photo_shot_list')))
                    <div class="rounded-xl border border-slate-200 p-4">
                        <h3 class="font-semibold text-slate-950">{{ $t("Photography shot list") }}</h3>
                        <p class="mt-1 text-sm font-semibold text-emerald-700">{{ $t("Ready to use") }} · {{ $t("Photograph only what your business actually has.") }}</p>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-base text-slate-800">
                            @foreach (data_get($preparedWork, 'photo_shot_list') as $shot)
                                <li>{{ $shot }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </section>
    @endif

    @if ($growthPlan !== [])
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="growth-plan-heading" data-section="growth-plan">
            <h2 id="growth-plan-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($chart) !!}{{ $t("Prioritized 30-day growth plan") }}</h2>
            <p class="mt-2 text-base leading-7 text-slate-700">{{ $t("A practical first-month sequence based on what this audit found. Nothing is published until you approve it.") }}</p>
            <p class="mt-2 rounded-lg bg-slate-50 px-4 py-3 text-sm leading-6 text-slate-700">{{ $presentation['capability_note'] }}</p>
            <ol class="mt-5 space-y-4">
                @foreach ($growthPlan as $week)
                    <li class="rounded-xl border border-slate-200 p-4">
                        <div class="flex items-start gap-3">
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary-100 text-sm font-bold text-primary-700">W{{ $week['week'] }}</span>
                            <div>
                                @if ($week['actions'] === [])
                                    <h3 class="text-base font-semibold text-slate-950">{{ $week['title'] }}</h3>
                                    <p class="mt-1 text-base leading-6 text-slate-800">{{ $week['detail'] }}</p>
                                    <p class="mt-1 text-sm text-slate-600">{{ $t("Who does it") }}: {{ $week['owner'] }} · {{ $t("Needs:") }} {{ $week['requires'] }}</p>
                                    <p class="mt-1 text-sm text-slate-600">{{ $t("Why it matters") }}: {{ $week['benefit'] }}</p>
                                @else
                                    <h3 class="text-base font-semibold text-slate-950">{{ $t("Week") }} {{ $week['week'] }}</h3>
                                    <ul class="mt-2 space-y-3 text-base leading-6 text-slate-800">
                                        @foreach ($week['actions'] as $action)
                                            <li>
                                                <strong>{{ $action['title'] }}</strong>
                                                <span class="block">{{ $action['detail'] }}</span>
                                                @if (filled($action['benefit'] ?? null))
                                                    <span class="block text-sm text-slate-600">{{ $t("Why it matters") }}: {{ $action['benefit'] }}</span>
                                                @endif
                                                <span class="block text-sm text-slate-600">{{ $t("Who does it") }}: {{ $action['owner'] }} · {{ $t("Needs:") }} {{ $action['requires'] }}</span>
                                                @if (filled($action['measure'] ?? null) || filled($action['follow_up'] ?? null))
                                                    <span class="block text-sm text-slate-600">@if (filled($action['measure'] ?? null)){{ $t("How we check") }}: {{ $action['measure'] }} @endif @if (filled($action['follow_up'] ?? null))· {{ $t("Check") }}: {{ $action['follow_up'] }}@endif</span>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if (($week['deferred'] ?? []) !== [])
                                        <p class="mt-3 text-sm leading-6 text-slate-600"><strong>{{ $t("Carry into the next cycle") }}:</strong></p>
                                        <ul class="mt-1 list-disc pl-5 text-sm leading-6 text-slate-600">
                                            @foreach ($week['deferred'] as $deferred)
                                                <li>{{ $deferred['title'] }}@if (filled($deferred['detail'] ?? null)) — {{ $deferred['detail'] }}@endif</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    @if (data_get($presentation, 'recurring.plan') !== null)
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="recurring-heading" data-section="recurring">
            @include('prospects.partials.recurring-plan', ['plan' => $presentation['recurring']['plan'], 'pdf' => false])
        </section>
    @endif

    @if ($presentation['owner_questions'] !== [])
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="questions-heading" data-section="questions">
            <h2 id="questions-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($question) !!}{{ $t("What I need from you") }}</h2>
            <p class="mt-2 text-base leading-6 text-slate-700">{{ $t("These answers help Greplio prepare the next improvements accurately.") }} If you plan to connect your Google profile, do that first: I may be able to read some of them, and you only confirm.</p>
            <ul class="mt-4 space-y-3">
                @foreach ($presentation['owner_questions'] as $request)
                    <li class="rounded-xl border border-slate-200 p-4 text-base">
                        <p class="font-semibold text-slate-950">{{ $request['topic'] }}</p>
                        <p class="mt-1 leading-6 text-slate-800">{{ $request['question'] }}</p>
                        <p class="mt-1 text-sm text-slate-600">{{ $request['unlocks'] }}</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if (data_get($presentation, 'recurring.measurement') !== null)
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="measurement-heading" data-section="measurement">
            @include('prospects.partials.progress-measurement', ['measurement' => $presentation['recurring']['measurement'], 'pdf' => false])
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="methodology-heading" data-section="methodology">
        @include('prospects.partials.methodology', ['pdf' => false])
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="calculator-heading" data-pdf-base="{{ $pdfUrl }}" data-locale="{{ $presentation['market']['locale'] }}" data-currency="{{ $presentation['market']['currency'] }}" data-default-value="{{ $presentation['calculator']['customer_value'] }}" data-default-customers="{{ $presentation['calculator']['customers'] }}"
        x-data='{
            customerValue: 0,
            customersPerMonth: 0,
            init() {
                this.customerValue = Number(this.$root.dataset.defaultValue);
                this.customersPerMonth = Number(this.$root.dataset.defaultCustomers);
            },
            fmt(value) {
                return new Intl.NumberFormat(this.$root.dataset.locale, { style: "currency", currency: this.$root.dataset.currency, maximumFractionDigits: 2 }).format(Number.isFinite(value) ? value : 0);
            },
            get valid() {
                return Number.isFinite(this.customerValue) && this.customerValue >= 0 && this.customerValue <= 100000000
                    && Number.isFinite(this.customersPerMonth) && this.customersPerMonth >= 0 && this.customersPerMonth <= 1000000;
            },
            get monthly() { return this.valid ? this.customerValue * this.customersPerMonth : null; },
            get annual() { return this.monthly === null ? null : this.monthly * 12; },
            get scenarioPdfUrl() {
                const base = this.$root.dataset.pdfBase || "";
                if (!base) return "#";
                const sep = base.includes("?") ? "&" : "?";
                return base + sep + "cv=" + encodeURIComponent(this.customerValue) + "&cp=" + encodeURIComponent(this.customersPerMonth);
            },
        }'>
        <h2 id="calculator-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($chart) !!}{{ $t("What could more customers mean for your business?") }}</h2>
        <p class="mt-2 text-base text-slate-700">{{ $t("See how much additional revenue a few new customers could bring.") }}</p>

        <div class="mt-5 grid gap-4 sm:grid-cols-2">
            <div>
                <label for="customer-value" class="block text-base font-semibold text-slate-900">{{ $t($presentation['calculator']['basis']) }}</label>
                <p class="text-sm text-slate-600">{{ $presentation['calculator']['basis_help'] }} {{ $t("Illustrative starting value; change it to your own figure.") }}</p>
                <div class="mt-2 flex items-center gap-2">
                    <span class="text-base font-semibold text-slate-600">{{ $presentation['market']['currency'] }}</span>
                    <input id="customer-value" type="number" inputmode="decimal" min="0" max="100000000" step="0.01" x-model.number="customerValue" class="min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2 text-base">
                </div>
            </div>
            <div>
                <label for="customers-per-month" class="block text-base font-semibold text-slate-900">{{ $presentation['calculator']['unit'] }} <span class="font-normal text-slate-600">{{ $t("(illustrative assumption)") }}</span></label>
                <input id="customers-per-month" type="number" inputmode="decimal" min="0" max="1000000" step="0.01" x-model.number="customersPerMonth" class="mt-2 min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2 text-base">
            </div>
        </div>

        <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
            <template x-if="!valid">
                <p class="text-base font-semibold text-amber-700">{{ $t("Enter valid, non-negative numbers to see the estimate.") }}</p>
            </template>
            <template x-if="valid">
                <dl class="space-y-2 text-base">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-700">{{ $t("Estimated additional monthly revenue") }}</dt>
                        <dd class="font-semibold text-slate-950" x-text="fmt(monthly)"></dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-700">{{ $t("Estimated additional annual revenue") }}</dt>
                        <dd class="font-semibold text-slate-950" x-text="fmt(annual)"></dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 border-t border-slate-200 pt-2">
                        <dt class="text-slate-700">{{ $t("Greplio subscription price") }}</dt>
                        <dd class="font-semibold text-slate-950">${{ number_format($aiPrice) }}{{ $t("/month per location") }}</dd>
                    </div>
                </dl>
            </template>
        </div>

        <p class="mt-4 text-sm leading-6 text-slate-600">{{ $t("This calculator uses your assumptions. It is an illustration of possible additional revenue, not a forecast or guarantee of customers, profit or ranking improvements.") }}</p>

        @if ($pdfUrl)
            <a :href="scenarioPdfUrl" class="mt-4 inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-slate-300 px-5 py-3 text-base font-semibold text-slate-900 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500">{!! $icon($download, 'inline h-5 w-5 text-slate-600') !!}{{ $t("Download PDF with these assumptions") }}</a>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="service-heading" data-section="service">
        <h2 id="service-heading" class="text-2xl font-semibold text-slate-950">{!! $sectionIcon($sparkle) !!}{{ $t("Greplio AI Manager") }}</h2>
        <p class="mt-3 text-base leading-7 text-slate-800">{{ $t("Greplio is a done-for-you Google Business Profile manager, planned at") }} <strong>${{ number_format($aiPrice) }}{{ $t("/month per location") }}</strong>. {{ $presentation['ai_manager_intro'] }}</p>

        <div class="mt-6 space-y-6">
            @foreach ($presentation['ai_manager_groups'] as $group)
            <div>
            <h3 class="text-lg font-semibold text-slate-950">{{ $t($group['title']) }}</h3>
            <p class="text-base text-slate-700">{{ $t($group['outcome']) }}</p>
            <div class="mt-3 space-y-3">
            @foreach ($group['features'] as $feature)
                @php($status = $featureStatus($feature['status'] ?? 'coming_soon'))
                <div class="rounded-xl border border-slate-200 p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        {!! $icon($featureIconMap[$feature['id']] ?? $sparkle, 'mr-1 inline h-5 w-5 shrink-0 text-primary-600') !!}
                        <h3 class="text-base font-semibold text-slate-950">{{ $feature['title'] }}</h3>
                        <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $status['class'] }}">{{ $status['label'] }}</span>
                    </div>
                    <div class="mt-2 text-base leading-6 text-slate-800">
                        <p><strong>{{ $t("What:") }}</strong> {{ $feature['what'] }}</p>
                        <p class="mt-1"><strong>{{ $t("Why:") }}</strong> {{ $feature['why'] }}</p>
                        @if (filled($feature['limitation'] ?? null) && ($feature['status'] ?? null) !== 'live')
                            <p class="mt-1 text-sm leading-5 text-slate-600">{{ $t($feature['limitation']) }}</p>
                        @endif
                    </div>
                </div>
            @endforeach
            </div>
            </div>
            @endforeach
        </div>

        <p class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-base leading-7 text-slate-800">{{ $trustStatement }}</p>

        <div class="mt-6 flex flex-col gap-3 sm:flex-row">
            @if ($activateIsLink)
                <a href="{{ $activateUrl }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">{{ $t("Get started with Greplio") }}</a>
            @else
                <form method="POST" action="{{ $activateFormAction }}" class="m-0">
                    @csrf
                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700 sm:w-auto">{{ $t("Get started with Greplio") }}</button>
                </form>
            @endif
            @if ($pdfUrl)
                <a href="{{ $pdfUrl }}" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-slate-300 px-5 py-3 text-base font-semibold text-slate-900 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500">{!! $icon($download, 'inline h-5 w-5 text-slate-600') !!}{{ $t("Download PDF") }}</a>
            @endif
        </div>
        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $t("The $") }}{{ number_format($aiPrice) }}{{ $t("/month AI Manager plan is not available to purchase yet. Getting started takes you to create your free Greplio account.") }}</p>
    </section>

    @if ($inline)
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="contact-heading" data-section="contact">
            <h2 id="contact-heading" class="text-2xl font-semibold text-slate-950">{{ $t("Get this report by email") }}</h2>
            <p class="mt-1 text-base text-slate-700">{{ $t("Optional. You can keep using the report without sharing contact details.") }}</p>
            @if ($contactSaved)
                <p class="mt-2 text-base font-semibold text-emerald-700">{{ $t("Thank you. I've saved that email for this report only.") }}</p>
            @else
                <form wire:submit="saveContact" class="mt-4 space-y-3">
                    <label for="prospect-email" class="block text-base font-semibold text-slate-900">{{ $t("Email") }}</label>
                    <input id="prospect-email" wire:model="email" type="email" autocomplete="email" class="min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2">
                    @error('email') <p class="text-base text-red-600">{{ $message }}</p> @enderror
                    <label class="flex items-start gap-3 text-base text-slate-800"><input wire:model="contactConsent" type="checkbox" class="mt-1 h-4 w-4 rounded border-slate-300 text-primary-600"> <span>{{ $t("I agree that Greplio may use this email to follow up about this report.") }}</span></label>
                    <button type="submit" class="min-h-11 rounded-lg border border-slate-300 px-5 py-3 font-semibold text-slate-900 hover:bg-slate-50">{{ $contactSaved ? 'Saved' : 'Save email' }}</button>
                </form>
            @endif
        </section>
    @endif

</article>
