<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 14mm 12mm 16mm 12mm; }
        body { font-family: 'Poppins', 'DejaVu Sans', sans-serif; color: #1e293b; font-size: 10.5px; line-height: 1.55; }
        .brand { border-bottom: 2px solid #6523d0; padding-bottom: 10px; margin-bottom: 16px; }
        .brand-mark { display: inline-block; width: 24px; height: 24px; line-height: 24px; text-align: center; border-radius: 7px; background: #6523d0; color: #fff; font-weight: 700; font-size: 14px; vertical-align: middle; }
        .brand-name { display: inline-block; font-size: 16px; font-weight: 700; color: #0f172a; vertical-align: middle; margin-left: 8px; }
        .brand-sub { color: #334155; font-size: 10px; margin-left: 4px; }
        h1 { font-size: 22px; color: #0f172a; margin: 0 0 2px; line-height: 1.25; }
        h2 { font-size: 14px; color: #6523d0; margin: 20px 0 8px; page-break-after: avoid; }
        h3 { font-size: 11.5px; color: #0f172a; margin: 12px 0 4px; page-break-after: avoid; }
        p { margin: 4px 0; }
        ul, ol { margin: 4px 0 8px 18px; padding: 0; }
        li { margin-bottom: 3px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 5px 6px; text-align: left; vertical-align: top; }
        thead th { border-bottom: 1px solid #cbd5e1; color: #334155; font-size: 9.5px; text-transform: none; }
        .muted { color: #475569; }
        .section { margin-bottom: 2px; }
        .section h2 { page-break-after: avoid; }
        .keep-together { page-break-inside: avoid; }
        .features td { font-size: 9.5px; line-height: 1.45; padding: 4px 6px; }
        tr { page-break-inside: avoid; }
        .header-meta { color: #334155; font-size: 10px; margin-top: 2px; }
        .info-table td:first-child { color: #334155; width: 28%; font-weight: 600; }
        .info-table td:last-child { color: #0f172a; }
        .vis-box { border: 1px solid #e2e8f0; border-left-width: 4px; border-radius: 8px; padding: 10px 12px; margin: 10px 0; background: #ffffff; }
        .vis-score { font-size: 30px; font-weight: 700; }
        .score { font-size: 26px; font-weight: 700; }
        .score-ring { width: 62px; height: 44px; padding-top: 18px; border: 7px solid #475569; border-radius: 38px; text-align: center; font-size: 22px; font-weight: 700; line-height: 0.9; }
        .score-ring span { font-size: 7px; color: #475569; }
        table.plain td { border: 0; vertical-align: middle; }
        table.meter { width: 100%; border-collapse: collapse; margin: 1px 0 6px; }
        table.meter td { height: 7px; padding: 0; border: 0; font-size: 1px; line-height: 7px; }
        .observed { background: #d1fae5; color: #065f46; }
        .missing { background: #fef3c7; color: #92400e; }
        .bar-bg { background: #e2e8f0; height: 6px; border-radius: 3px; margin-top: 3px; overflow: hidden; }
        .bar { height: 6px; border-radius: 3px; }
        .badge { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 8.5px; font-weight: 700; }
        .needs { background: #fef3c7; color: #92400e; }
        .ready { background: #d1fae5; color: #065f46; }
        .neutral { background: #e2e8f0; color: #334155; }
        .recommendation { border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px; margin: 8px 0; page-break-inside: avoid; }
    </style>
</head>
<body>
    @php
        $presentation = app(\App\Services\Prospects\ProspectReportPresentation::class)->forReport($report);
        $t = fn (string $text): string => $presentation['l10n'][$text] ?? app(\App\Services\Prospects\ReportLocalizer::class)->translate($text, $presentation['market']['code']);
        $preparedWork = $presentation['prepared_work'];
        $readiness = $presentation['profile_readiness'];
        $localVisibility = $presentation['local_visibility'];
        $competitorRows = $presentation['competitors'];
        $reputation = $presentation['reputation'];
        $score = $readiness['score'];
        $scoreHex = $score === null ? '#64748b' : ($score < 60 ? '#b91c1c' : ($score <= 90 ? '#92400e' : '#15803d'));
        $lvScore = $localVisibility['score'];
        $lvHex = $lvScore === null ? '#64748b' : ($lvScore < 60 ? '#b91c1c' : ($lvScore <= 90 ? '#92400e' : '#15803d'));
        $confirmationRequests = collect(data_get($preparedWork, 'confirmation_requests', []))->filter();
        $preparedCount = collect([
            filled(data_get($preparedWork, 'review_invitation.text')),
            filled(data_get($preparedWork, 'description.text')),
            filled(data_get($preparedWork, 'services')),
            filled(data_get($preparedWork, 'google_posts')),
            filled(data_get($preparedWork, 'photo_shot_list')),
        ])->filter()->count();
        $hours = $presentation['opening_hours'];
        $trackingKeywords = $presentation['tracking_keywords'];
        $keywordHighlights = $presentation['keyword_highlights'] ?? [];
        $identity = $presentation['identity_verification'];
        $profileFindings = $presentation['profile_findings'];
        $reviewsActivity = $presentation['reviews_activity'];
        $postActivity = $presentation['post_activity'];
        $aiVisibility = $presentation['ai_search_visibility'];
        $growthPlan = $presentation['growth_plan'];
        $calculator = $calculator ?? ['customer_value' => $presentation['calculator']['customer_value'], 'customers' => $presentation['calculator']['customers']];
        $thirtySecond = $presentation['thirty_second_summary'];
        $aiFeatures = $presentation['ai_manager_features'];
        $aiPrice = $presentation['ai_manager_price'];
        $trustStatement = $presentation['ai_manager_trust_statement'];
        $featureStatus = fn (string $status): string => match ($status) {
            'live' => 'Available',
            'partial' => 'Partially available',
            default => 'Coming soon',
        };
        $calculatorMonthly = (float) $calculator['customer_value'] * (float) $calculator['customers'];
        $calculatorAnnual = $calculatorMonthly * 12;
        // The same digit grouping the web calculator shows for this market.
        [$decimalMark, $thousandsMark] = str_starts_with((string) $presentation['market']['locale'], 'en') ? ['.', ','] : [',', '.'];
        $money = fn (float $value): string => number_format($value, 2, $decimalMark, $thousandsMark);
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

    <div class="brand">
        <span class="brand-mark">G</span><span class="brand-name">Greplio</span><span class="brand-sub">{{ $t("Growth Audit") }}</span>
    </div>

    <h1>{{ $report->business_name }}</h1>
    <p class="header-meta">Report created {{ $presentation['freshness']['created_on'] }} · Evidence collected {{ $presentation['freshness']['evidence_range'] }} · {{ $report->audit_mode === 'connected' ? 'Connected audit (authorized Google data)' : 'Public audit (public data only)' }}</p>
    <p class="header-meta">PDF exported {{ $presentation['freshness']['shown_on'] }}</p>

    @if ($presentation['growth_summary'] ?? null)
        <div class="section" data-section="growth-summary">
            @include('prospects.partials.growth-summary', ['summary' => $presentation['growth_summary'], 'pdf' => true])
        </div>
    @else
    <div class="section keep-together" data-section="thirty-second">
        <h2>{{ $t("Your audit in 30 seconds") }}</h2>
        <p>{{ $thirtySecond }}</p>
    </div>
    @endif

    @php
        $pdfBand = match ($readiness['band'] ?? 'unknown') {
            'good' => ['#15803d', 'Looking good'],
            'opportunity' => ['#b45309', 'Improvement opportunity'],
            'critical' => ['#b91c1c', 'Issues needing attention'],
            default => ['#475569', 'Not enough evidence'],
        };
        $pdfCoverage = (int) round(($readiness['evidence_coverage'] ?? 0) * 100);
        $pdfRating = data_get($report->business_snapshot, 'rating');
        $pdfReviews = data_get($report->business_snapshot, 'review_count');
        $pdfPhotos = data_get($report->business_snapshot, 'total_photos');
    @endphp
    <div class="section keep-together" data-section="health">
        <h2>{{ $t("Your Google Business health") }}</h2>
        @if ($score !== null)
            <table class="plain"><tr>
                <td style="width: 100px;"><div class="score-ring" style="border-color: {{ $pdfBand[0] }}; color: {{ $pdfBand[0] }};">{{ $score }}<br><span>out of 100</span></div></td>
                <td><strong style="font-size: 14px; color: {{ $pdfBand[0] }};">{{ $readiness['label'] }}</strong></td>
            </tr></table>
            <p>{{ $t("This is Greplio’s profile health score. It combines how complete and useful your Google profile is with your reputation. It is not an official Google score and it does not predict rankings.") }} {{ $readiness['explanation'] }} {{ $t("Evidence coverage") }}: {{ $pdfCoverage }}%.</p>
        @else
            <p>{{ $t("I do not have enough verified information for a reliable health score yet, so I am not showing a number.") }} {{ $t("Evidence coverage") }}: {{ $pdfCoverage }}%.</p>
        @endif
        <table>
            <tr>
                <th>{{ $t("Google rating") }}</th><th>{{ $t("Reviews") }}</th><th>{{ $t("Photos") }}</th><th>{{ $t("Maps visibility") }}</th>
            </tr>
            <tr>
                <td>{{ is_numeric($pdfRating) ? number_format((float) $pdfRating, 1).' / 5' : 'Not available' }}</td>
                <td>{{ is_numeric($pdfReviews) ? number_format((int) $pdfReviews) : 'Not available' }}</td>
                <td>{{ is_numeric($pdfPhotos) ? number_format((int) $pdfPhotos) : 'Not available' }}</td>
                <td>{{ ($localVisibility['valid_observations'] ?? 0) > 0 ? $localVisibility['top_three_observations'].' of '.$localVisibility['valid_observations'].' sampled spots in the top three' : 'Not measured' }}</td>
            </tr>
        </table>
        @if ($sortedOpportunities->isNotEmpty() && ! ($presentation['growth_summary'] ?? null))
            <h3>{{ $t("Your top priorities") }}</h3>
            @foreach ($sortedOpportunities->take(5) as $priority)
                <p style="margin: 2px 0;">{{ $loop->iteration }}. {{ $priority['title'] ?? '' }}</p>
            @endforeach
        @endif
        @if ($presentation['headline_limits'] !== [])
            <p class="muted"><strong>{{ $t("Measurement limits") }}:</strong> {{ implode(' ', $presentation['headline_limits']) }}</p>
        @endif
    </div>

    <div class="section keep-together" data-section="inventory">
        @include('prospects.partials.prepared-inventory', ['inventory' => $presentation['prepared_inventory'], 'pdf' => true])
    </div>

    @php
        $businessOverview = $presentation['business_overview'] ?? app(\App\Services\Prospects\ProspectReportPresentation::class)->businessOverview($report);
        $factStatus = fn (string $status): string => match ($status) {
            'confirmed_fact' => $t('Confirmed'),
            'observed_evidence' => $report->audit_mode === 'connected' ? $t('From your profile') : $t('From public listing'),
            'hypothesis' => $t('Likely, needs confirmation'),
            default => $t('Not confirmed'),
        };
    @endphp
    <div class="section keep-together" data-section="business-overview">
        <h2>{{ $t("Business overview") }}</h2>
        <p>{{ $businessOverview['lead'] }}</p>

        @if (($businessOverview['standout'] ?? null) !== null)
            <div class="callout">
                <h3>{{ $t("What stands out") }}</h3>
                <p>{{ $businessOverview['standout'] }}</p>
            </div>
        @endif

        @if ($businessOverview['facts'] !== [])
            <table class="info-table">
                @foreach ($businessOverview['facts'] as $fact)
                    <tr>
                        <td>{{ $t($fact['label']) }}</td>
                        <td>{{ $fact['value'] }} <span class="badge neutral">{{ $factStatus($fact['status']) }}</span></td>
                    </tr>
                @endforeach
            </table>
        @endif

        @if ($businessOverview['customer_reading'] !== [])
            <h3>{{ $t("What customers likely consider") }}</h3>
            <ul>
                @foreach ($businessOverview['customer_reading'] as $reading)
                    <li>{{ $t($reading['label']) }}: {{ $t($reading['text']) }}</li>
                @endforeach
            </ul>
        @endif

        @if ($businessOverview['uncertainties'] !== [])
            <h3>{{ $t("What is still uncertain") }}</h3>
            <ul>
                @foreach ($businessOverview['uncertainties'] as $uncertainty)
                    <li>{{ $t($uncertainty) }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="section keep-together" data-section="identity">
        <h2>{{ $t("How I verified this business") }}</h2>
        <p>{{ $t("This audit is for") }} <strong>{{ $identity['business_name'] }}</strong>{{ $identity['address'] !== '' ? ' at '.$identity['address'] : '' }}{{ $t(". The exact listing was confirmed before anything else was measured.") }}</p>
        <table class="info-table">
            <tr><td>{{ $t("Verification method") }}</td><td>{{ $identity['method_label'] }}</td></tr>
            @if ($identity['place_id'] || $identity['cid'])
                <tr><td>{{ $t("Google identifier") }}</td><td>{{ $identity['place_id'] ?: $identity['cid'] }}</td></tr>
            @endif
            @if ($identity['latitude'] !== null && $identity['longitude'] !== null)
                <tr><td>{{ $t("Verified coordinates") }}</td><td>{{ number_format($identity['latitude'], 6) }}, {{ number_format($identity['longitude'], 6) }}</td></tr>
            @endif
        </table>
    </div>

    @php
        $informationalTopics = collect(data_get($report->search_demand, 'informational_topics', []));
    @endphp

    @if ($presentation['keyword_inventory']['rows'] !== [])
        <div class="section" data-section="search-demand">
            <h2>{{ $t("How customers find your business") }}</h2>
            <p class="muted">{{ $t("These are the searches I researched for your category and area. Search terms stay in the language customers use; I explain each one in English. Demand is shown only where a provider measured it. “Search demand not available” means unknown, not zero.") }}</p>
            @if (($keywordHighlights['acquisition'] ?? []) !== [])
                <h3>{{ $t("Key customer searches") }}</h3>
                @foreach ($keywordHighlights['acquisition'] as $keyword)
                    <p><strong>{{ $keyword['keyword'] }}</strong>
                        @if ($keyword['local_volume'] !== null) · {{ number_format($keyword['local_volume']) }} {{ $t("in your city") }}@endif
                        @if ($keyword['national_volume'] !== null) · {{ number_format($keyword['national_volume']) }} {{ $t("nationally") }}@endif
                    </p>
                    <p class="muted">{{ $keyword['meaning'] }}</p>
                @endforeach
            @endif
            @if (($keywordHighlights['candidate_services'] ?? []) !== [])
                <h3>{{ $t("Offerings and venue types worth checking") }}</h3>
                <p class="muted">{{ $t("These are not confirmed offerings. I only act on them if the business confirms them.") }}</p>
                @foreach ($keywordHighlights['candidate_services'] as $keyword)
                    <p><strong>{{ $keyword['keyword'] }}</strong></p>
                    <p class="muted">{{ $keyword['meaning'] }}</p>
                @endforeach
            @endif
            <h3>{{ $t("Full keyword research") }}</h3>
            <table>
                <thead><tr><th>{{ $t("Search") }}</th><th>{{ $t("What the customer wants") }}</th><th>{{ $t("Monthly demand") }}</th><th>{{ $t("Status") }}</th></tr></thead>
                <tbody>
                    @foreach ($presentation['keyword_inventory']['rows'] as $row)
                        <tr>
                            <td><strong>{{ $row['keyword'] }}</strong><br><span class="muted">{{ $t($row['kind']) }}</span></td>
                            <td>{{ $row['meaning'] !== '' ? $row['meaning'] : $t('Relevant to your category and area.') }}</td>
                            <td>
                                @if ($row['local_volume'] !== null){{ number_format($row['local_volume']) }} {{ $t("in your city") }}<br>@endif
                                @if ($row['national_volume'] !== null){{ number_format($row['national_volume']) }} {{ $t("nationally") }}<br>@endif
                                @if ($row['demand_note']){{ $t($row['demand_note']) }}@endif
                            </td>
                            <td>{{ $t($row['status']) }}@if ($row['measured'])<br><span class="muted">{{ $t("found at") }} {{ $row['measured']['found'] }}/{{ $row['measured']['valid'] }} · {{ $t("best position") }} {{ $row['measured']['best'] ?? '—' }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($presentation['keyword_inventory']['note'])
                <p class="muted">{{ $presentation['keyword_inventory']['note'] }}</p>
            @endif
            @if ($presentation['keyword_inventory']['selection_note'])
                <p class="muted">{{ $presentation['keyword_inventory']['selection_note'] }}</p>
            @endif
            @if ($presentation['keyword_inventory']['scanned'] !== [])
                <p class="muted">{{ $t("Exact searches measured on Google Maps") }}: {{ collect($presentation['keyword_inventory']['scanned'])->pluck('keyword')->implode(' · ') }}.</p>
            @endif
        </div>
    @endif

    @if ($trackingKeywords !== [])
        <div class="section" data-section="tracking-keywords">
            <h2>{{ $t("Tracking keywords") }}</h2>
            <p class="muted">{{ count($trackingKeywords) === 1 ? $t("The search measured and tracked in this audit. It is one way customers look for a business like yours; the other wordings above are not measured yet.") : $t("Distinct customer-need terms chosen for ongoing visibility tracking.") }}</p>
            @foreach ($trackingKeywords as $trackingKeyword)
                <p><strong>{{ $trackingKeyword['keyword'] }}</strong>@if (filled($trackingKeyword['intent'])) — {{ $trackingKeyword['intent'] }}@endif · {{ $t($trackingKeyword['status'] ?? 'Not measured') }}</p>
                @if (filled($trackingKeyword['why']))
                    <p class="muted">{{ $trackingKeyword['why'] }}</p>
                @endif
            @endforeach
        </div>
    @endif

    @if ($informationalTopics->isNotEmpty())
        <div class="section" data-section="informational-topics">
            <h2>{{ $t("Questions worth answering") }}</h2>
            @foreach ($informationalTopics as $topic)
                <p><strong>{{ $topic['keyword'] }}</strong></p>
                @if (filled($topic['why_it_matters'] ?? null))
                    <p class="muted">{{ $t($topic['why_it_matters']) }}</p>
                @endif
            @endforeach
        </div>
    @endif

    <div class="section" data-section="local-visibility">
        <h2>{{ $t("Your local Google visibility") }}</h2>
        @if ($localVisibility['sufficient_evidence'])
            <div class="vis-box" style="border-left-color: {{ $lvHex }};">
                <strong style="color: {{ $lvHex }};">{{ $t("Local visibility:") }} <span class="vis-score">{{ $lvScore }}%</span></strong>
                <p>{{ $localVisibility['top_three_observations'] }} {{ $t("of") }} {{ $localVisibility['valid_observations'] }} {{ $t("valid sampled searches showed this business in positions 1–3.") }}</p>
                <p class="muted">{{ $t("Average position where found:") }} {{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }} {{ $t("· Best rank:") }} {{ $localVisibility['best_position'] ?? '—' }} {{ $t("· Top 10:") }} {{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }}</p>
            </div>
        @else
            <div class="vis-box" style="border-left-color: #64748b;">
                <strong>{{ $t("Local visibility: not enough evidence") }}</strong>
            </div>
        @endif
        <p class="muted">{{ $localVisibility['disclaimer'] }}</p>
        @foreach (($presentation['measurement_history'] ?? []) as $scan)
            <p class="muted">Earlier measurement: “{{ $scan['keyword'] ?? '' }}” from {{ $scan['valid'] }} valid points on {{ $scan['measured_on'] ?? '' }} (top 3 {{ $scan['top_three'] }}, top 10 {{ $scan['top_ten'] }}).</p>
        @endforeach
        @if ($presentation['keyword_inventory']['language_note'] ?? null)
            <p><strong>Indicative measurement only:</strong> this scan did not use your market’s language. See the note under the maps.</p>
        @endif
    </div>

    <div class="section" data-section="ranking">
        @php
            $pdfHeatmaps = collect(app(\App\Services\Prospects\LocalVisibilityService::class)->authoritativeScans((array) $report->search_visibility)['current'])
                ->filter(fn ($scan) => filled(data_get($scan, 'points')))
                ->values();
            if ($pdfHeatmaps->isEmpty()) {
                $legacy = data_get($report->search_visibility, 'heatmap');
                $pdfHeatmaps = filled(data_get($legacy, 'points')) ? collect([$legacy]) : collect();
            }
        @endphp
        <h2>{{ $t("Geographic rankings") }}</h2>
        @php
            $rankingNarrative = $presentation['ranking_narrative'] ?? ['summary' => null, 'investigations' => [], 'opportunities' => []];
            $perKeyword = $presentation['ranking_intelligence']['per_keyword'] ?? [];
            $offeringVisibility = $presentation['ranking_intelligence']['offering_visibility'] ?? ['offerings' => []];
        @endphp
        @if (filled($rankingNarrative['summary'] ?? null))
            <p>{{ $rankingNarrative['summary'] }}</p>
            @if (($rankingNarrative['investigations'] ?? []) !== [])
                <p><strong>{{ $t("Worth investigating") }}:</strong> {{ collect($rankingNarrative['investigations'])->pluck('question')->implode(' ') }}</p>
            @endif
        @endif
        @if (($perKeyword ?? []) !== [])
            <table>
                <thead><tr><th>{{ $t("Search") }}</th><th>{{ $t("Found") }}</th><th>{{ $t("Top 3") }}</th><th>{{ $t("Top 10") }}</th><th>{{ $t("Best") }}</th></tr></thead>
                <tbody>
                    @foreach ($perKeyword as $row)
                        <tr><td><strong>{{ $row['keyword'] }}</strong></td><td>{{ $row['found'] }}/{{ $row['valid_points'] }}</td><td>{{ $row['top_three'] }}/{{ $row['valid_points'] }}</td><td>{{ $row['top_ten'] }}/{{ $row['valid_points'] }}</td><td>{{ $row['best_position'] ?? '—' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @if ($pdfHeatmaps->isEmpty())
        @endif
        @foreach ($pdfHeatmaps as $pdfHeatmap)
            @php
                $pdfPoints = collect(data_get($pdfHeatmap, 'points', []));
                $pdfUnavailable = $pdfPoints->where('status', 'provider_failure')->count();
                $pdfTopThree = $pdfPoints->filter(fn ($p) => ($p['status'] ?? null) !== 'provider_failure' && is_numeric($p['position'] ?? null) && $p['position'] <= 3)->count();
                $pdfTopTen = $pdfPoints->filter(fn ($p) => ($p['status'] ?? null) !== 'provider_failure' && is_numeric($p['position'] ?? null) && $p['position'] <= 10)->count();
                $grid = data_get($pdfHeatmap, 'grid');
                $gridLabel = is_numeric(data_get($grid, 'columns')) && is_numeric(data_get($grid, 'rows'))
                    ? data_get($grid, 'columns').'×'.data_get($grid, 'rows')
                    : $pdfPoints->count().' points';
            @endphp
            @php
$matrix = app(\App\Services\Prospects\ProspectReportPresentation::class)->heatmapMatrix((array) $pdfHeatmap, $presentation['market']['code'] === 'RO');
@endphp
            <div class="keep-together">
            @if ($loop->first)<h2>{{ $t("Geographic rankings") }}</h2>@endif
            <div class="vis-box">
                <strong>{{ data_get($pdfHeatmap, 'keyword') ?: 'Sampled search' }}</strong>
                @if ($matrix)
                    <table style="width: 100%; border: none; border-collapse: collapse;"><tr><td style="width: 46%; vertical-align: top; border: none; padding: 0;">
                    <table style="margin: 6px 0; border-collapse: separate; border-spacing: 2px; width: auto;">
                        @foreach ($matrix['rows'] as $matrixRow)
                            <tr>
                                @foreach ($matrixRow as $cell)
                                    <td style="width: 30px; height: 22px; padding: 0; text-align: center; font-size: 8pt; font-weight: 600; border: {{ $cell['center'] ? '2px solid #0f172a' : '1px solid #cbd5e1' }}; background: {{ $cell['bg'] }}; color: {{ $cell['fg'] }};">{{ $cell['label'] }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                    </td><td style="vertical-align: top; border: none; padding: 0 0 0 10px; line-height: 1.3;">
                    <p>
                        {{ $t("Valid measurements:") }} {{ $matrix['valid'] }}/{{ $matrix['total'] }}
                        @if ($matrix['valid'] > 0)
                            · Top 3: {{ $matrix['top_three'] }}/{{ $matrix['valid'] }} {{ $t("· Top 10:") }} {{ $matrix['top_ten'] }}/{{ $matrix['valid'] }}· Found at: {{ $matrix['found'] }}/{{ $matrix['valid'] }} · Best position: {{ $matrix['best_position'] ?? '—' }}@if ($matrix['average_found'] !== null) · Average position where found: {{ $matrix['average_found'] }}@endif
                        @endif
                        @if ($matrix['unavailable'] > 0) · Not measured: {{ $matrix['unavailable'] }}@endif
                        @if ($matrix['extent']) · Area about {{ $matrix['extent'] }}@endif @if ($matrix['spacing']) · {{ $matrix['spacing'] }}@endif.
                    </p>
                    <p>{{ $matrix['interpretation'] }}</p>
                    @foreach ($presentation['heatmap_legend'] as $swatch)
                        <p style="margin: 1px 0; line-height: 1.3;"><span style="display: inline-block; width: 30px; text-align: center; font-size: 7.5pt; font-weight: 600; border: 1px solid #94a3b8; background: {{ $swatch['bg'] }}; color: {{ $swatch['fg'] }};">{{ $swatch['sample'] }}</span> <span style="font-size: 8.5pt;">{{ $t($swatch['label']) }}</span></p>
                    @endforeach
                    </td></tr></table>
                @else
                <p>
                    {{ $gridLabel }} {{ $t("grid.") }}
                    @if ($pdfUnavailable === $pdfPoints->count())
                        These observations were temporarily unavailable, so no ranking is shown for this search.
                    @else
                        {{ $t("Top 3:") }} {{ $pdfTopThree }}/{{ $pdfPoints->count() }} {{ $t("· Top 10:") }} {{ $pdfTopTen }}/{{ $pdfPoints->count() }} {{ $t("· Unavailable:") }} {{ $pdfUnavailable }}.
                    @endif
                </p>
                @endif
            </div>
            </div>
        @endforeach
        @if ($presentation['keyword_inventory']['language_note'] ?? null)
            <p><strong>{{ $presentation['keyword_inventory']['language_note'] }}</strong></p>
        @endif
        <p class="muted">{{ $t("North is at the top; the outlined cell is your business location. Colours are explained next to each map. This is a sampled snapshot, not a guarantee of future visibility.") }}</p>
        @if ($presentation['area_leaders'] !== [])
            <div>
            <h3>{{ $t("Who appears most in these Maps searches") }}</h3>
            <p class="muted">{{ $t("Share of sampled points where each business appears in the Google Maps results. These are search-result competitors, which can differ from the same-category businesses compared below.") }}</p>
            <table>
                <thead><tr><th>{{ $t("Business") }}</th><th>Google category</th><th>{{ $t("Rating") }}</th><th>{{ $t("Reviews") }}</th><th>{{ $t("Top 3") }}</th><th>{{ $t("Top 10") }}</th></tr></thead>
                <tbody>
                    @if ($presentation['area_target'])
                        <tr><th style="font-weight: 700;">{{ $presentation['area_target']['name'] }} ({{ $t("you") }})</th><td>{{ $presentation['area_target']['category'] }}</td><td>{{ $presentation['area_target']['rating'] ?? '—' }}</td><td>{{ $presentation['area_target']['review_count'] ?? '—' }}</td><td>{{ $presentation['area_target']['top_three'] }} ({{ $presentation['area_target']['top_three_share'] }}%)</td><td>{{ $presentation['area_target']['top_ten'] }} ({{ $presentation['area_target']['top_ten_share'] }}%)</td></tr>
                    @endif
                    @foreach ($presentation['area_leaders'] as $leader)
                        <tr><th style="font-weight: 400;">{{ $leader['name'] }}<br><span class="muted">{{ $leader['relevance'] }}</span></th><td>{{ $leader['category'] }}</td><td>{{ $leader['rating'] ?? '—' }}</td><td>{{ $leader['review_count'] ?? '—' }}</td><td>{{ $leader['top_three'] }} ({{ $leader['top_three_share'] }}%)</td><td>{{ $leader['top_ten'] }} ({{ $leader['top_ten_share'] }}%)</td></tr>
                    @endforeach
                </tbody>
            </table>
                <p class="muted">Appearing in the same search does not show that these businesses compete for the same customers: I have not collected what they offer.</p>
            </div>
        @endif
        @foreach ($presentation['earlier_scans'] as $scan)
            @if ($loop->first)<p class="muted">{{ $t("Earlier measurements of other searches, not combined with the current one:") }}</p>@endif
            <p class="muted">{{ $scan['keyword'] }} ({{ $scan['measured_on'] }}): {{ $t("found at") }} {{ $scan['found'] }}/{{ $scan['valid'] }}, {{ $t("top three at") }} {{ $scan['top_three'] }}</p>
        @endforeach
        @foreach (($presentation['measurement_comparison'] ?? []) as $comparison)
            @if (! ($comparison['comparable'] ?? false))
                <p class="muted">{{ $t("The retained measurements for") }} “{{ $comparison['keyword'] ?? '' }}” {{ $t("used different scopes, so no before-and-after movement is shown.") }}</p>
                @continue
            @endif
            @php $movement = $comparison['movement'] ?? []; @endphp
            <p><strong>{{ $comparison['keyword'] }}</strong> — {{ $t("Changed cells") }}: {{ $movement['changed_cells'] ?? 0 }} · {{ $t("Improved") }} {{ $movement['improved_cells'] ?? 0 }} · {{ $t("Declined") }} {{ $movement['declined_cells'] ?? 0 }} · {{ $t("Unchanged") }} {{ $movement['unchanged_cells'] ?? 0 }}</p>
            <p class="muted">{{ $t("Before") }}: {{ $t("top 3") }} {{ $comparison['baseline']['top_three_observations'] ?? '—' }}/{{ $comparison['baseline']['valid_observations'] ?? '—' }} · {{ $t("After") }}: {{ $t("top 3") }} {{ $comparison['follow_up']['top_three_observations'] ?? '—' }}/{{ $comparison['follow_up']['valid_observations'] ?? '—' }}</p>
        @endforeach
        @if (filled(data_get($report->search_visibility, 'queries')))
            <p class="muted">{{ $t("Single-point checks: one search each from your own location. They are not comparable with the grid measurements.") }}</p>
            @foreach (data_get($report->search_visibility, 'queries') as $query)
                <p><strong>{{ $query['query'] }}</strong> — {{ ($query['status'] ?? null) === 'provider_failure' ? 'Not available right now' : (is_numeric($query['position'] ?? null) ? 'Position '.$query['position'] : 'Not observed in sampled results') }}</p>
            @endforeach
        @elseif ($pdfHeatmaps->isEmpty())
            <p>{{ $t("No sampled geographic ranking data was available.") }}</p>
        @endif
    </div>

    @if ($competitorRows)
        <div class="section" data-section="comparison">
            <h2>{{ $t("How you compare with other businesses") }}</h2>
            <table>
                <thead><tr><th>{{ $t("Business") }}</th><th>{{ $t("Rating") }}</th><th>{{ $t("Reviews") }}</th><th>{{ $t("Top-3 observations") }}</th><th>{{ $t("Top-10 observations") }}</th></tr></thead>
                <tbody>
                    @foreach ($competitorRows as $row)
                        <tr>
                            <th style="font-weight: {{ $row['is_subject'] ? 700 : 400 }};">{{ $row['name'] }}@if ($row['relevance'])<br><span class="muted">{{ implode(' · ', array_filter([$row['category'] ?? '', $row['relevance'], $row['distance'] ?? null])) }}</span>@endif</th>
                            <td>{{ $row['rating'] ?? '—' }}</td>
                            <td>{{ $row['review_count'] ?? '—' }}</td>
                            <td>{{ (int) ($row['top_three_cells'] ?? 0) }} {{ ($row['cell_denominator'] ?? 0) > 0 ? 'of '.$row['cell_denominator'] : '' }}</td>
                            <td>{{ (int) ($row['top_ten_cells'] ?? 0) }} {{ ($row['cell_denominator'] ?? 0) > 0 ? 'of '.$row['cell_denominator'] : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="muted">{{ $presentation['relevance_note'] }}</p>
            @if ($presentation['competitor_stats'])
                <h3>{{ $t("What this means for you") }}</h3>
                @foreach ($presentation['competitor_stats']['notes'] as $note)
                    <p>{{ $note }}</p>
                @endforeach
                <p class="muted">{{ $presentation['competitor_stats']['scope'] }}</p>
            @endif
            <p class="muted">{{ $t("These are relevant businesses found for your category; how far each one is from you is shown only where it was measured. The “Who appears most in these Maps searches” table above shows the businesses that appeared most often in the measured search results, which can be different businesses.") }}</p>
        </div>
    @endif

    <div class="section" data-section="profile-findings">
        <h2>{{ $t("Complete profile analysis") }}</h2>
        <p class="muted">{{ $t("Every part of your Google profile: what I could see, and what I need from you. Nothing here is guessed.") }}</p>

        @php
            $pdfServiceInventory = $profileFindings['service_inventory'] ?? [];
            $pdfProfileOpportunities = collect($presentation['opportunities'])->filter(fn ($opportunity): bool => in_array($opportunity['field'] ?? '', ['business_description', 'primary_category', 'service_list', 'products', 'attributes', 'regular_hours', 'primary_phone', 'website', 'media'], true));
            $pdfConfirmedNames = collect($pdfServiceInventory['confirmed'] ?? [])->map(fn ($service): string => mb_strtolower(trim((string) ($service['name'] ?? ''))))->filter()->all();
            $pdfPreparedServices = collect(data_get($preparedWork, 'services'))->filter(fn ($service): bool => ! in_array(mb_strtolower(trim((string) ($service['name'] ?? ''))), $pdfConfirmedNames, true))->values();
            $pdfPreparedDescription = trim((string) data_get($preparedWork, 'description.text'));
            $pdfCurrentDescription = trim((string) data_get($report->business_snapshot, 'description'));
            $pdfDescriptionDiffers = filled($pdfPreparedDescription) && mb_strtolower($pdfPreparedDescription) !== mb_strtolower($pdfCurrentDescription);
            $pdfPreparedPrimary = trim((string) data_get($preparedWork, 'categories.primary'));
            $pdfCategoryDiffers = filled($pdfPreparedPrimary) && mb_strtolower($pdfPreparedPrimary) !== mb_strtolower(trim((string) $report->category));
        @endphp

        @if ($pdfProfileOpportunities->isNotEmpty())
            <h3>{{ $t("What I recommend for your profile") }}</h3>
            @foreach ($pdfProfileOpportunities->take(4) as $opportunity)
                <p><strong>{{ $opportunity['title'] ?? '' }}</strong> — {{ $opportunity['why_it_matters'] ?? '' }}</p>
            @endforeach
        @endif

        @if ($pdfDescriptionDiffers || $pdfPreparedServices->isNotEmpty() || $pdfCategoryDiffers)
            <h3>{{ $t("Prepared profile changes") }}</h3>
            @if ($pdfCategoryDiffers)
                <p><strong>{{ $t("Primary category") }}:</strong> {{ $pdfPreparedPrimary }}</p>
            @endif
            @if ($pdfDescriptionDiffers)
                <p><strong>{{ $t("Business description") }}:</strong> {{ $pdfPreparedDescription }}</p>
            @endif
            @if ($pdfPreparedServices->isNotEmpty())
                <p><strong>{{ $t("Services") }}:</strong> {{ $pdfPreparedServices->pluck('name')->filter()->implode(', ') }}</p>
            @endif
        @elseif (($pdfServiceInventory['confirmed'] ?? []) !== [] || ($pdfServiceInventory['candidates'] ?? []) !== [])
            <p>{{ $t("No profile changes are ready yet: the visible profile information is already accounted for.") }}</p>
        @endif

        @if (($pdfServiceInventory['confirmed'] ?? []) !== [])
            <h3>{{ $t("Offerings I can already see") }}</h3>
            @foreach (array_slice($pdfServiceInventory['confirmed'], 0, 8) as $service)
                <p><strong>{{ $service['name'] }}</strong>@if (filled($service['description'] ?? null)) — {{ $service['description'] }}@endif</p>
            @endforeach
        @endif

        @if (($pdfServiceInventory['candidates'] ?? []) !== [])
            <h3>{{ $t("Offerings to confirm") }}</h3>
            @foreach (array_slice($pdfServiceInventory['candidates'], 0, 8) as $service)
                <p><strong>{{ $service['name'] }}</strong>@if (filled($service['proposed_description'] ?? null)) — {{ $service['proposed_description'] }}@endif</p>
            @endforeach
        @endif

        <table class="info-table">
            <thead><tr><th style="width: 22%;">Profile field</th><th style="width: 52%;">What I found</th><th style="width: 26%;">Status</th></tr></thead>
            @foreach ($profileFindings['checklist'] as $row)
                <tr style="page-break-inside: avoid;"><td>{{ $t($row['field']) }}</td><td>{{ $row['value'] ?? '—' }}@if ($row['owner_action'])<br><span class="muted">{{ $t("Your part") }}: {{ $t($row['owner_action']) }}</span>@endif</td><td><span class="badge {{ match ($row['state']) { 'observed' => 'observed', 'not_found', 'confirmed_empty' => 'missing', default => 'neutral' } }}">{{ $t($row['label']) }}</span></td></tr>
            @endforeach
        </table>
        @foreach ($profileFindings['checklist_legend'] as $item)
            <p class="muted"><strong>{{ $t($item['label']) }}</strong>: {{ $t($item['meaning']) }}</p>
        @endforeach
    </div>

    <div class="section" data-section="readiness">
        <h2>{{ $t("How your health score is built") }}</h2>
        @if ($readiness['score'] !== null)
            <p><span class="score" style="color: {{ $scoreHex }}">{{ $score }}</span>/100 — <strong style="color: {{ $scoreHex }};">{{ $readiness['label'] }}</strong></p>
        @else
            <p><strong>{{ $t("Not enough evidence") }}</strong></p>
        @endif
        <p>{{ $readiness['explanation'] }}</p>
        @foreach ($readiness['components'] as $component)
            @php
                $componentBar = $component['score'] === null ? '#94a3b8' : ($component['score'] < 60 ? '#b91c1c' : ($component['score'] <= 90 ? '#92400e' : '#15803d'));
            @endphp
            <p><strong>{{ $component['label'] }}</strong> — {{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</p>
            @include('prospects.partials.pdf-meter', ['percent' => $component['score'] === null ? 0 : (int) $component['score'], 'colour' => $componentBar])
        @endforeach
        @if ($presentation['executive_summary']['strengths'] !== [])
            <h3>{{ $t("What's already working") }}</h3>
            <ul>@foreach ($presentation['executive_summary']['strengths'] as $strength)<li>{{ $t($strength) }}</li>@endforeach</ul>
        @endif
        <h3>{{ $t("How the score is calculated") }}</h3>
        <ul>@foreach ($readiness['methodology']['rows'] as $row)<li><strong>{{ $row['label'] }}</strong> — {{ $row['assessed'] ? 'weight '.$row['weight_share_percent'].'% of the score' : 'left out (not observable)' }}. {{ $row['basis'] }}</li>@endforeach</ul>
        <p>{{ $readiness['methodology']['aggregation'] }} {{ $readiness['methodology']['rounding'] }}</p>
        <p>{{ $readiness['methodology']['coverage'] }}</p>
        <p class="muted">{{ $readiness['methodology']['version_note'] }}</p>
        <p class="muted">{{ $readiness['disclaimer'] }}</p>
    </div>

    <div class="section" data-section="reputation">
        <h2>{{ $t("Reviews and reputation") }}</h2>
        @if ($reputation['rating'] !== null && $reputation['review_count'] !== null)
            <p>{{ $t("This business shows a Google rating of") }} <strong>{{ $reputation['rating'] }} / 5</strong> {{ $t("across") }} <strong>{{ $reputation['review_count'] }}</strong> {{ $t("reviews.") }}</p>
        @else
            <p>{{ $t("Public rating and review information was not available.") }}</p>
        @endif
        @if ($reputation['distribution'] !== [])
            <div class="keep-together">
            <h3>{{ $t("Rating distribution") }}</h3>
            <table>
                @foreach ($reputation['distribution'] as $row)
                    <tr><td style="width: 12%;">{{ $row['stars'] }} ★</td><td style="width: 18%;">{{ $row['count'] }} ({{ $row['percent'] }}%)</td><td>@include('prospects.partials.pdf-meter', ['percent' => (int) $row['percent'], 'colour' => $row['stars'] >= 4 ? '#15803d' : ((int) $row['stars'] === 3 ? '#b45309' : '#b91c1c')])</td></tr>
                @endforeach
            </table>
            <p>{{ $reputation['positive_percent'] }}% {{ $t("of the") }} {{ $reputation['distribution_total'] }} {{ $t("ratings are 4 or 5 stars and") }} {{ $reputation['critical_percent'] }}% {{ $t("are 1 or 2 stars. This comes from the rating breakdown Google shows publicly.") }}</p>
            </div>
        @endif
        @if ($reviewsActivity['insights'])
            <h3>{{ $t("What customers say") }}</h3>
            <p class="muted">{{ $reviewsActivity['insights']['basis'] }}</p>
            <table>@foreach ($reviewsActivity['insights']['coverage'] as $row)<tr><td style="padding: 2px 16px 2px 0;">{{ $row['label'] }}</td><td style="padding: 2px 0;"><strong>{{ $row['value'] }}</strong></td></tr>@endforeach</table>
            <p><strong>{{ $reviewsActivity['insights']['replies'] }}</strong> {{ $reviewsActivity['insights']['recent'] }}</p>
            @foreach (['positive' => 'What customers praise', 'complaints' => 'What customers criticise'] as $key => $title)
                @if ($reviewsActivity['insights'][$key] !== [])
                    <h3>{{ $t($title) }}</h3>
                    @foreach ($reviewsActivity['insights'][$key] as $theme)
                        <p style="page-break-inside: avoid;"><strong>{{ $theme['theme'] }}</strong> — {{ $theme['mentions'] === 1 ? $t('1 review (single mention)') : $theme['mentions'].' '.$t('reviews') }}@if ($theme['last_mentioned']), {{ $t("last mentioned") }} {{ $theme['last_mentioned'] }}@endif
                            @if ($theme['excerpt'])<br><span class="muted">“{{ $theme['excerpt'] }}” ({{ $theme['excerpt_english'] }})</span>@endif@if ($theme['note'] ?? null)<br><span class="muted"><strong>{{ $theme['note'] }}</strong></span>@endif</p>
                    @endforeach
                @endif
            @endforeach
            @if ($reviewsActivity['insights']['recommendations'] !== [])
                <h3>{{ $t("What I recommend") }}</h3>
                <ul>@foreach ($reviewsActivity['insights']['recommendations'] as $recommendation)<li>{{ $recommendation['action'] }}</li>@endforeach</ul>
            @endif
            @if ($reviewsActivity['insights']['reply_drafts'] !== [])
                <h3>{{ $t("Replies I prepared for you to review") }}</h3>
                <p class="muted">{{ $t("Illustrative drafts for real reviews that had no owner reply. Nothing has been published; edit anything before you use it.") }}</p>
                @foreach ($reviewsActivity['insights']['reply_drafts'] as $draft)
                    <div style="page-break-inside: avoid;">
                        <p class="muted">{{ $draft['rating'] !== null ? $draft['rating'].'★ ' : '' }}{{ $t(($draft['shortened'] ?? false) ? 'review excerpt' : 'review') }}@if ($draft['written_on']) · {{ $draft['written_on'] }}@endif: “{{ $draft['review_excerpt'] }}”@if ($draft['selected_because'] ?? '')<br>Chosen as: {{ mb_strtolower($draft['selected_because']) }} without an owner reply.@endif</p>
                        <p>{{ $draft['reply'] }}@if ($draft['reply_english'] !== '' && $draft['reply_english'] !== $draft['reply'])<br><span class="muted">{{ $t("In English:") }} {{ $draft['reply_english'] }}</span>@endif</p>
                        @if ($draft['neutral'])<p class="muted">A deliberately neutral reply. Add only what you know to be true.</p>@endif
                    </div>
                @endforeach
            @endif
        @elseif ($reviewsActivity['observed'])
            <h3>{{ $t("Recent review activity") }}</h3>
            <p>{{ $t("Sampled recent reviews:") }} <strong>{{ $reviewsActivity['sampled_count'] }}</strong> {{ $t("· Latest observed review:") }} {{ $reviewsActivity['latest_review_age_days'] === null ? '—' : $reviewsActivity['latest_review_age_days'].' days ago' }} {{ $t("· Observed owner replies:") }} {{ $reviewsActivity['observed_owner_replies'] }} {{ $t("of") }} {{ $reviewsActivity['sampled_count'] }}</p>
            @foreach ($reviewsActivity['recent'] as $recentReview)
                <p><strong>{{ $recentReview['rating'] !== null ? $recentReview['rating'].'★' : 'Review' }}</strong>@if ($recentReview['date']) · {{ $recentReview['date'] }}@endif — “{{ $recentReview['text'] }}”</p>
                @if (filled($recentReview['owner_reply']))
                    <p class="muted">{{ $t("Owner reply: “") }}{{ $recentReview['owner_reply'] }}”</p>
                @endif
            @endforeach
        @else
            <p class="muted">{{ $reviewsActivity['explanation'] }}</p>
        @endif
        @if ($reputation['review_growth_plan'] !== [])
            <h3>{{ $t("A neutral way to grow reviews") }}</h3>
            <p class="muted">{{ $t("Google requires review requests to be neutral and never to select customers by expected sentiment.") }}</p>
            <ol>@foreach ($reputation['review_growth_plan'] as $step)<li>{{ $step }}</li>@endforeach</ol>
        @endif
    </div>

    <div class="section" data-section="posts">
        <h2>{{ $t("Posts and photos") }}</h2>
        @if ($postActivity['observed'])
            <p>{{ $t("I observed") }} <strong>{{ $postActivity['sampled_count'] }}</strong> {{ $t("recent public post(s)") }}{{ $postActivity['latest_post_age_days'] === null ? '' : ($presentation['market']['code'] === 'RO' ? ', cea mai recentă fiind de acum aproximativ '.$postActivity['latest_post_age_days'].' zi(le)' : ', the most recent about '.$postActivity['latest_post_age_days'].' day(s) ago') }}.</p>
            @foreach ($postActivity['recent'] as $post)
                @if (filled($post['date']))<p><strong>{{ $post['date'] }}</strong></p>@endif
                @if (filled($post['text']))<p>{{ $post['text'] }}</p>@endif
            @endforeach
        @else
            <p class="muted">{{ $postActivity['limitations'][0] ?? 'No recent public posts were observed.' }}</p>
        @endif
        @if ($postActivity['total_photos'] !== null)
            <p>{{ $t("This profile shows") }} <strong>{{ $postActivity['total_photos'] }}</strong> {{ $t("public photo(s).") }} Their dates, subjects and quality were not assessed.</p>
        @endif
    
        @include('prospects.partials.content-plan', ['pdf' => true])
        @if ($presentation['content_ideas'] !== [])
            <h3>Content ideas from your reviews</h3>
            <p class="muted">These are topics, not written posts. Use only what is true today.</p>
            <ul>@foreach ($presentation['content_ideas'] as $idea)<li>{{ $idea }}</li>@endforeach</ul>
        @endif
</div>

    <div class="section" data-section="ai-visibility">
        <h2>{{ $t("AI search visibility") }}</h2>
        <p>{{ $aiVisibility['statement'] }}</p>
    </div>

    <div class="section" data-section="report-summary">
        <h2>{{ $t("What I found") }}</h2>
        <p>{{ $presentation['executive_summary']['lead'] }}</p>

        @if ($presentation['executive_summary']['strengths'] !== [])
            <h3>{{ $t("What's already working well") }}</h3>
            <ul>
                @foreach ($presentation['executive_summary']['strengths'] as $strength)
                    <li>{{ $t($strength) }}</li>
                @endforeach
            </ul>
        @endif

        

        @if ($presentation['executive_summary']['uncertainties'] !== [])
            <h3>{{ $t("What's still uncertain") }}</h3>
            <ul>
                @foreach ($presentation['executive_summary']['uncertainties'] as $uncertainty)
                    <li>{{ $t($uncertainty) }}</li>
                @endforeach
            </ul>
        @endif

        <p>{{ $presentation['executive_summary']['next'] }}</p>
    </div>

    <div class="section" data-section="opportunities">
        <h2>{{ $t("Key recommendations") }}</h2>
        @forelse ($sortedOpportunities as $index => $opportunity)
            <div class="recommendation">
                <h3>{{ $index + 1 }}. {{ $t($opportunity['title']) }} <span class="badge {{ ($opportunity['requires_confirmation'] ?? false) ? 'needs' : 'ready' }}">{{ $t($opportunity['badge']) }}</span></h3>
                <p><strong>{{ $t("What I found:") }}</strong> {{ $t($opportunity['observed']) }}</p>
                <p><strong>{{ $t("Why it matters:") }}</strong> {{ $t($opportunity['why_it_matters']) }}</p>
                @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
                    <p><strong>{{ $t("What I prepared:") }}</strong> {{ $t($opportunity['improvement']) }}</p>
                @endif
                <p><strong>{{ $t("How Greplio helps:") }}</strong> {{ $t($opportunity['greplio_can_help'] ?? 'Greplio prepares and manages this with your approval.') }}</p>
            </div>
        @empty
            <p>{{ $t("No substantial immediate weakness was verified.") }}</p>
        @endforelse
    </div>

    @if ($preparedCount > 0)
        <div class="section" data-section="prepared">
            <h2>{{ $t("Prepared improvements") }}</h2>
            <p class="muted">{{ $t("Draft material prepared from this audit. Nothing is published until approved.") }}</p>
            @if (filled(data_get($preparedWork, 'description.text')))
                <h3>{{ $t("Business description") }} <span class="badge {{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'ready' : 'needs' }}">{{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'Ready for approval' : 'Needs confirmation' }}</span></h3>
                <p>{{ data_get($preparedWork, 'description.text') }}</p>
            @endif
            @if (filled(data_get($preparedWork, 'services')))
                <h3>{{ $t("Relevant services") }}</h3>
                @foreach (data_get($preparedWork, 'services') as $service)
                    <p><strong>{{ $service['name'] }}</strong> — {{ $service['description'] ?? 'Needs confirmation' }}</p>
                @endforeach
            @endif
            @if (filled(data_get($preparedWork, 'google_posts')))
                <h3>{{ $t("Proposed Google posts") }}</h3>
                @foreach (data_get($preparedWork, 'google_posts') as $post)
                    <p><strong>{{ $post['title'] }}</strong> — {{ $post['body'] }}</p>
                @endforeach
            @endif
            @if (filled(data_get($preparedWork, 'review_invitation.text')))
                <h3>{{ $t("Neutral review invitation") }} ({{ data_get($preparedWork, 'review_invitation.language') }})</h3>
                <p><span class="badge needs">{{ $t(data_get($preparedWork, 'review_invitation.status_label', 'Awaiting your verified review link')) }}</span></p>
                <p class="recommendation">{{ data_get($preparedWork, 'review_invitation.text') }}</p>
                @if (data_get($preparedWork, 'review_invitation.language') !== 'English')
                    <p class="muted">{{ $t("English meaning") }}: {{ data_get($preparedWork, 'review_invitation.english') }}</p>
                @endif
                <p class="muted">{{ data_get($preparedWork, 'review_invitation.note') }}</p>
            @endif
            @if (filled(data_get($preparedWork, 'photo_shot_list')))
                <h3>{{ $t("Photography shot list") }} <span class="badge ready">{{ $t("Ready to use") }}</span></h3>
                <p class="muted">{{ $t("Photograph only what your business actually has.") }}</p>
                <ul>@foreach (data_get($preparedWork, 'photo_shot_list') as $shot)<li>{{ $shot }}</li>@endforeach</ul>
            @endif
        </div>
    @endif

    @if ($growthPlan !== [])
        <div class="section" data-section="growth-plan">
            @foreach ($growthPlan as $week)
                <div class="keep-together">
                @if ($loop->first)
            <h2>{{ $t("Prioritized 30-day growth plan") }}</h2>
            <p class="muted">{{ $presentation['capability_note'] }}</p>
            <p class="muted">{{ $t("A practical first-month sequence based on this audit. Nothing is published until approved.") }}</p>
                @endif
                <div class="recommendation">
                    @if ($week['actions'] === [])
                        <h3>{{ $week['title'] }}</h3>
                        <p>{{ $week['detail'] }}</p>
                        <p class="muted">{{ $t("Who does it") }}: {{ $week['owner'] }} · {{ $t("Needs:") }} {{ $week['requires'] }}</p>
                        <p class="muted">{{ $t("Why it matters") }}: {{ $week['benefit'] }}</p>
                    @else
                        <h3>{{ $t("Week") }} {{ $week['week'] }}</h3>
                        @foreach ($week['actions'] as $action)
                            <p><strong>{{ $action['title'] }}</strong><br>{{ $action['detail'] }}@if (filled($action['benefit'] ?? null))<br><span class="muted">{{ $t("Why it matters") }}: {{ $action['benefit'] }}</span>@endif<br><span class="muted">{{ $t("Who does it") }}: {{ $action['owner'] }} · {{ $t("Needs:") }} {{ $action['requires'] }}@if (filled($action['measure'] ?? null)) · {{ $t("How we check") }}: {{ $action['measure'] }}@endif @if (filled($action['follow_up'] ?? null)) · {{ $t("Check") }}: {{ $action['follow_up'] }}@endif</span></p>
                        @endforeach
                        @if (($week['deferred'] ?? []) !== [])
                            <p class="muted">{{ $t("Carry into the next cycle") }}:</p>
                            @foreach ($week['deferred'] as $deferred)
                                <p class="muted">{{ $deferred['title'] }}@if (filled($deferred['detail'] ?? null)) — {{ $deferred['detail'] }}@endif</p>
                            @endforeach
                        @endif
                    @endif
                </div>
                </div>
            @endforeach
        </div>
    @endif

    @if (data_get($presentation, 'recurring.plan') !== null)
        <div class="section" data-section="recurring">
            @include('prospects.partials.recurring-plan', ['plan' => $presentation['recurring']['plan'], 'pdf' => true])
        </div>
    @endif

    @if ($presentation['owner_questions'] !== [])
        <div class="section" data-section="questions">
            <h2>{{ $t("What I need from you") }}</h2>
            <p class="muted">{{ $t("These answers help Greplio prepare the next improvements accurately.") }} If you plan to connect your Google profile, do that first: I may be able to read some of them, and you only confirm.</p>
            @foreach ($presentation['owner_questions'] as $request)
                <p><strong>{{ $request['topic'] }}</strong> — {{ $request['question'] }} <span class="muted">{{ $request['unlocks'] }}</span></p>
            @endforeach
        </div>
    @endif

    @if (data_get($presentation, 'recurring.measurement') !== null)
        <div class="section" data-section="measurement">
            @include('prospects.partials.progress-measurement', ['measurement' => $presentation['recurring']['measurement'], 'pdf' => true])
        </div>
    @endif

    <div class="section" data-section="methodology">
        @include('prospects.partials.methodology', ['pdf' => true])
    </div>

    <div class="section keep-together" data-section="calculator">
        <h2>{{ $t("What could more customers mean for your business?") }}</h2>
        <p>{{ $t("See how much additional revenue a few new customers could bring.") }}</p>
        <table class="info-table">
            <tr><td>{{ $t($presentation['calculator']['basis']) }}</td><td>{{ $money((float) $calculator['customer_value']) }} {{ $presentation['market']['currency'] }}</td></tr>
            <tr><td>{{ $presentation['calculator']['unit'] }} (illustrative assumption)</td><td>{{ number_format((float) $calculator['customers'], 2) }}</td></tr>
            <tr><td>{{ $t("Estimated additional monthly revenue") }}</td><td>{{ $money($calculatorMonthly) }} {{ $presentation['market']['currency'] }}</td></tr>
            <tr><td>{{ $t("Estimated additional annual revenue") }}</td><td>{{ $money($calculatorAnnual) }} {{ $presentation['market']['currency'] }}</td></tr>
            <tr><td>{{ $t("Greplio subscription price") }}</td><td>${{ number_format($aiPrice) }}{{ $t("/month per location") }}</td></tr>
        </table>
        <p class="muted">{{ $t("This calculator uses your assumptions. It is an illustration of possible additional revenue, not a forecast or guarantee of customers, profit or ranking improvements.") }}</p>
    </div>

    <div class="section" data-section="service">
        <h2>{{ $t("Greplio AI Manager") }}</h2>
        <p>{{ $t("Greplio is a done-for-you Google Business Profile manager, planned at") }} <strong>${{ number_format($aiPrice) }}{{ $t("/month per location") }}</strong>. {{ $presentation['ai_manager_intro'] }}</p>

        @foreach ($presentation['ai_manager_groups'] as $group)
        <h3 style="font-size: 12px; margin-top: 12px;">{{ $t($group['title']) }} <span class="muted" style="font-weight: 400;">— {{ $t($group['outcome']) }}</span></h3>
        <table class="features">
            @foreach ($group['features'] as $feature)
                <tr>
                    <td style="width: 24%;"><strong>{{ $feature['title'] }}</strong><br><span class="badge {{ ($feature['status'] ?? 'coming_soon') === 'live' ? 'ready' : (($feature['status'] ?? 'coming_soon') === 'partial' ? 'needs' : 'neutral') }}">{{ $featureStatus($feature['status'] ?? 'coming_soon') }}</span></td>
                    <td><strong>{{ $t("What:") }}</strong> {{ $feature['what'] }} <strong>{{ $t("Why:") }}</strong> {{ $feature['why'] }}@if (filled($feature['limitation'] ?? null) && ($feature['status'] ?? null) !== 'live')<br><span class="muted">{{ $t($feature['limitation']) }}</span>@endif</td>
                </tr>
            @endforeach
        </table>
        @endforeach
        <p>{{ $trustStatement }}</p>
        <p><strong>{{ $t("Get started with Greplio.") }}</strong> {{ $t("The $") }}{{ number_format($aiPrice) }}{{ $t("/month AI Manager plan is not available to purchase yet. Getting started takes you to create your free Greplio account.") }}</p>
    </div>

</body>
</html>
