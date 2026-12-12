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
        .header-meta { color: #334155; font-size: 10px; margin-top: 2px; }
        .info-table td:first-child { color: #334155; width: 28%; font-weight: 600; }
        .info-table td:last-child { color: #0f172a; }
        .vis-box { border: 1px solid #e2e8f0; border-left-width: 4px; border-radius: 8px; padding: 10px 12px; margin: 10px 0; background: #ffffff; }
        .vis-score { font-size: 30px; font-weight: 700; }
        .score { font-size: 26px; font-weight: 700; }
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
            filled(data_get($preparedWork, 'description.text')),
            filled(data_get($preparedWork, 'services')),
            filled(data_get($preparedWork, 'google_posts')),
            filled(data_get($preparedWork, 'photo_shot_list')),
        ])->filter()->count();
        $hours = $presentation['opening_hours'];
        $trackingKeywords = $presentation['tracking_keywords'];
        $identity = $presentation['identity_verification'];
        $profileFindings = $presentation['profile_findings'];
        $reviewsActivity = $presentation['reviews_activity'];
        $postActivity = $presentation['post_activity'];
        $aiVisibility = $presentation['ai_search_visibility'];
        $growthPlan = $presentation['growth_plan'];
        $calculator = $calculator ?? ['customer_value' => 1000.0, 'customers' => 5.0];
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

    <div class="brand">
        <span class="brand-mark">G</span><span class="brand-name">Greplio</span><span class="brand-sub">Growth Audit</span>
    </div>

    <h1>{{ $report->business_name }}</h1>
    <p class="header-meta">Prepared {{ $report->observed_at?->format('j F Y') }} · {{ $report->audit_mode === 'connected' ? 'Connected audit (authorized Google data)' : 'Public audit (public data only)' }}</p>

    <div class="section keep-together">
        <h2>Your audit in 30 seconds</h2>
        <p>{{ $thirtySecond }}</p>
    </div>

    <div class="section keep-together">
        <h2>Business overview</h2>
        <table class="info-table">
            <tr><td>Address</td><td>{{ $report->address ?: 'Not available' }}</td></tr>
            <tr><td>Category</td><td>{{ $report->category ?: 'Not available' }}</td></tr>
            <tr><td>Website</td><td>{{ data_get($report->business_snapshot, 'website') ?: 'Not available' }}</td></tr>
            <tr><td>Telephone</td><td>{{ data_get($report->business_snapshot, 'phone') ?: 'Not available' }}</td></tr>
            <tr><td>Opening hours</td><td>{{ $hours ?: 'Not available' }}</td></tr>
            <tr><td>Google rating</td><td>{{ is_numeric(data_get($report->business_snapshot, 'rating')) ? number_format((float) data_get($report->business_snapshot, 'rating'), 1).' / 5' : 'Not available' }}</td></tr>
            <tr><td>Review count</td><td>{{ is_numeric(data_get($report->business_snapshot, 'review_count')) ? number_format((int) data_get($report->business_snapshot, 'review_count')) : 'Not available' }}</td></tr>
        </table>
    </div>

    <div class="section keep-together">
        <h2>How I verified this business</h2>
        <p>This audit is for <strong>{{ $identity['business_name'] }}</strong>{{ $identity['address'] !== '' ? ' at '.$identity['address'] : '' }}. The exact listing was confirmed before anything else was measured.</p>
        <table class="info-table">
            <tr><td>Verification method</td><td>{{ $identity['method_label'] }}</td></tr>
            @if ($identity['place_id'] || $identity['cid'])
                <tr><td>Google identifier</td><td>{{ $identity['place_id'] ?: $identity['cid'] }}</td></tr>
            @endif
            @if ($identity['latitude'] !== null && $identity['longitude'] !== null)
                <tr><td>Verified coordinates</td><td>{{ number_format($identity['latitude'], 6) }}, {{ number_format($identity['longitude'], 6) }}</td></tr>
            @endif
        </table>
    </div>

    <div class="section keep-together">
        <h2>Local visibility</h2>
        @if ($localVisibility['sufficient_evidence'])
            <div class="vis-box" style="border-left-color: {{ $lvHex }};">
                <strong style="color: {{ $lvHex }};">Local visibility: <span class="vis-score">{{ $lvScore }}%</span></strong>
                <p>{{ $localVisibility['top_three_observations'] }} of {{ $localVisibility['valid_observations'] }} valid sampled searches showed this business in positions 1–3.</p>
                <p class="muted">Average rank: {{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }} · Best rank: {{ $localVisibility['best_position'] ?? '—' }} · Top 10: {{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }}</p>
            </div>
        @else
            <div class="vis-box" style="border-left-color: #64748b;">
                <strong>Local visibility: not enough evidence</strong>
            </div>
        @endif
        <p class="muted">{{ $localVisibility['disclaimer'] }}</p>
    </div>

    <div class="section">
        <h2>What I found</h2>
        <p>{{ $presentation['executive_summary']['lead'] }}</p>

        @if ($presentation['executive_summary']['strengths'] !== [])
            <h3>What's already working well</h3>
            <ul>
                @foreach ($presentation['executive_summary']['strengths'] as $strength)
                    <li>{{ $strength }}</li>
                @endforeach
            </ul>
        @endif

        @if ($presentation['executive_summary']['opportunities'] !== [])
            <h3>The most important opportunities</h3>
            <ol>
                @foreach ($presentation['executive_summary']['opportunities'] as $opportunity)
                    <li><strong>{{ $opportunity['title'] }}</strong> — {{ $opportunity['detail'] }}</li>
                @endforeach
            </ol>
        @endif

        @if ($presentation['executive_summary']['uncertainties'] !== [])
            <h3>What's still uncertain</h3>
            <ul>
                @foreach ($presentation['executive_summary']['uncertainties'] as $uncertainty)
                    <li>{{ $uncertainty }}</li>
                @endforeach
            </ul>
        @endif

        <p>{{ $presentation['executive_summary']['next'] }}</p>
    </div>

    @php
        $acquisitionKeywords = collect(data_get($report->search_demand, 'acquisition_keywords', data_get($report->search_demand, 'keywords', [])));
        $informationalTopics = collect(data_get($report->search_demand, 'informational_topics', []));
        $candidateServices = collect(data_get($report->search_demand, 'candidate_services', []));
    @endphp
    @if ($acquisitionKeywords->isNotEmpty())
        <div class="section">
            <h2>What potential customers search for</h2>
            <p class="muted">Relevant searches for {{ data_get($report->search_demand, 'country') ?? 'this market' }}, with demand shown separately for city and country where measured. Estimates are not Google Business Profile impressions or guaranteed customers.</p>
            @foreach ($acquisitionKeywords as $keyword)
                @if (is_numeric($keyword['search_volume_local'] ?? null))
                    <p><strong>{{ $keyword['keyword'] }}</strong> — {{ number_format((int) $keyword['search_volume_local']).' monthly searches (city estimate)' }}</p>
                @elseif (is_numeric($keyword['search_volume_national'] ?? null))
                    <p><strong>{{ $keyword['keyword'] }}</strong> — {{ number_format((int) $keyword['search_volume_national']).' monthly searches (country estimate)' }}</p>
                @else
                    <p><strong>{{ $keyword['keyword'] }}</strong> — No volume estimate</p>
                @endif
                @if (filled($keyword['why_it_matters'] ?? null))
                    <p class="muted">{{ $keyword['why_it_matters'] }}</p>
                @endif
                @if (($keyword['requires_confirmation'] ?? false) === true)
                    <p class="muted">Needs owner confirmation before use.</p>
                @endif
            @endforeach
            @if (data_get($report->search_demand, 'limitations'))
                <p class="muted">{{ implode(' ', data_get($report->search_demand, 'limitations')) }}</p>
            @endif
        </div>
    @endif

    @if ($trackingKeywords !== [])
        <div class="section">
            <h2>Tracking keywords</h2>
            <p class="muted">Three semantically distinct terms chosen for ongoing visibility tracking.</p>
            @foreach ($trackingKeywords as $trackingKeyword)
                <p><strong>{{ $trackingKeyword['keyword'] }}</strong>@if (filled($trackingKeyword['intent'])) — {{ $trackingKeyword['intent'] }}@endif</p>
                @if (filled($trackingKeyword['why']))
                    <p class="muted">{{ $trackingKeyword['why'] }}</p>
                @endif
            @endforeach
        </div>
    @endif

    @if ($informationalTopics->isNotEmpty())
        <div class="section">
            <h2>Questions worth answering</h2>
            @foreach ($informationalTopics as $topic)
                <p><strong>{{ $topic['keyword'] }}</strong></p>
                @if (filled($topic['why_it_matters'] ?? null))
                    <p class="muted">{{ $topic['why_it_matters'] }}</p>
                @endif
            @endforeach
        </div>
    @endif

    @if ($candidateServices->isNotEmpty())
        <div class="section">
            <h2>Services to confirm</h2>
            @foreach ($candidateServices as $service)
                <p><strong>{{ $service['keyword'] }}</strong></p>
                @if (filled($service['why_it_matters'] ?? null))
                    <p class="muted">{{ $service['why_it_matters'] }}</p>
                @endif
                <p class="muted">Needs owner confirmation before use.</p>
            @endforeach
        </div>
    @endif

    <div class="section">
        <h2>Geographic rankings</h2>
        @if (filled(data_get($report->search_visibility, 'queries')))
            @foreach (data_get($report->search_visibility, 'queries') as $query)
                <p><strong>{{ $query['query'] }}</strong> — {{ ($query['status'] ?? null) === 'provider_failure' ? 'Not available right now' : (is_numeric($query['position'] ?? null) ? 'Position '.$query['position'] : 'Not observed in sampled results') }}</p>
            @endforeach
        @else
            <p>No sampled geographic ranking data was available.</p>
        @endif
        @php
            $pdfHeatmaps = collect(data_get($report->search_visibility, 'geographic', []))
                ->filter(fn ($scan) => filled(data_get($scan, 'points')))
                ->values();
            if ($pdfHeatmaps->isEmpty()) {
                $legacy = data_get($report->search_visibility, 'heatmap');
                $pdfHeatmaps = filled(data_get($legacy, 'points')) ? collect([$legacy]) : collect();
            }
        @endphp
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
            <div class="vis-box keep-together">
                <strong>{{ data_get($pdfHeatmap, 'keyword') ?: 'Sampled search' }}</strong>
                @if ($matrix)
                    <table style="margin: 6px 0; border-collapse: separate; border-spacing: 2px; width: auto;">
                        @foreach ($matrix['rows'] as $matrixRow)
                            <tr>
                                @foreach ($matrixRow as $cell)
                                    <td style="width: 30px; height: 22px; padding: 0; text-align: center; font-size: 8pt; font-weight: 600; border: {{ $cell['center'] ? '2px solid #0f172a' : '1px solid #cbd5e1' }}; background: {{ $cell['bg'] }}; color: {{ $cell['fg'] }};">{{ $cell['label'] }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                    <p>
                        Valid measurements: {{ $matrix['valid'] }}/{{ $matrix['total'] }}
                        @if ($matrix['valid'] > 0)
                            · Top 3: {{ $matrix['top_three'] }}/{{ $matrix['valid'] }} · Top 10: {{ $matrix['top_ten'] }}/{{ $matrix['valid'] }}@if ($matrix['average_found'] !== null) · Average position where found: {{ $matrix['average_found'] }}@endif
                        @endif
                        @if ($matrix['unavailable'] > 0) · Not measured: {{ $matrix['unavailable'] }}@endif
                        @if ($matrix['extent']) · Area about {{ $matrix['extent'] }}@endif.
                    </p>
                @else
                <p>
                    {{ $gridLabel }} grid.
                    @if ($pdfUnavailable === $pdfPoints->count())
                        These observations were temporarily unavailable, so no ranking is shown for this search.
                    @else
                        Top 3: {{ $pdfTopThree }}/{{ $pdfPoints->count() }} · Top 10: {{ $pdfTopTen }}/{{ $pdfPoints->count() }} · Unavailable: {{ $pdfUnavailable }}.
                    @endif
                </p>
                @endif
            </div>
        @endforeach
        <p class="muted">North is at the top; the outlined cell is your business location. Green = positions 1–3 · Amber = 4–10 · Dark grey = 11 or lower · Light grey = not found in the sampled results · White “–” = not measured. This is a sampled snapshot, not a guarantee of future visibility.</p>
        @if ($presentation['area_leaders'] !== [])
            <h3>Who leads in your area</h3>
            <p class="muted">Share of measured areas where each business appears in the Google Maps results across the tracked searches.</p>
            <table>
                <thead><tr><th>Business</th><th>Rating</th><th>Reviews</th><th>Top 3</th><th>Top 10</th></tr></thead>
                <tbody>
                    @foreach ($presentation['area_leaders'] as $leader)
                        <tr><th style="font-weight: 400;">{{ $leader['name'] }}</th><td>{{ $leader['rating'] ?? '—' }}</td><td>{{ $leader['review_count'] ?? '—' }}</td><td>{{ $leader['top_three_share'] }}%</td><td>{{ $leader['top_ten_share'] }}%</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if ($competitorRows)
        <div class="section">
            <h2>How you compare nearby</h2>
            <table>
                <thead><tr><th>Business</th><th>Rating</th><th>Reviews</th><th>Best sampled position</th></tr></thead>
                <tbody>
                    @foreach ($competitorRows as $row)
                        <tr>
                            <th style="font-weight: {{ $row['is_subject'] ? 700 : 400 }};">{{ $row['name'] }}</th>
                            <td>{{ $row['rating'] ?? '—' }}</td>
                            <td>{{ $row['review_count'] ?? '—' }}</td>
                            <td>{{ $row['is_subject'] ? 'Your listing' : ($row['sampled_best_position'] ?? '—') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="section">
        <h2>Google profile findings</h2>
        <table class="info-table">
            <tr><td>Primary category</td><td>{{ $profileFindings['primary_category'] ?? 'Not available' }}</td></tr>
            @if ($profileFindings['additional_categories'] !== [])
                <tr><td>Additional categories</td><td>{{ implode(', ', $profileFindings['additional_categories']) }}</td></tr>
            @endif
            @if ($profileFindings['total_photos'] !== null)
                <tr><td>Public photos</td><td>{{ $profileFindings['total_photos'] }}</td></tr>
            @endif
        </table>
        @if ($profileFindings['services'] !== [])
            <h3>Services</h3>
            @foreach ($profileFindings['services'] as $service)
                <p><strong>{{ $service['name'] }}</strong>@if (filled($service['description'])) — {{ $service['description'] }}@endif @if (filled($service['price']))({{ $service['price'] }})@endif</p>
            @endforeach
        @endif
        @if ($profileFindings['attributes'] !== [])
            <h3>Attributes observed</h3>
            @foreach ($profileFindings['attributes'] as $attribute)
                <p><strong>{{ $attribute['group'] }}:</strong> {{ implode(', ', $attribute['values']) }}</p>
            @endforeach
        @endif
        <h3>Accessibility</h3>
        @if ($profileFindings['accessibility']['observed'])
            @if ($profileFindings['accessibility']['available'] !== [])
                <p>{{ implode(', ', $profileFindings['accessibility']['available']) }}</p>
            @endif
            @if ($profileFindings['accessibility']['unavailable'] !== [])
                <p class="muted">Not available: {{ implode(', ', $profileFindings['accessibility']['unavailable']) }}</p>
            @endif
        @else
            <p>Accessibility details were not observed in this public data source.</p>
        @endif
    </div>

    <div class="section">
        <h2>Profile optimization</h2>
        @if ($readiness['score'] !== null)
            <p><span class="score" style="color: {{ $scoreHex }}">{{ $score }}</span>/100 — <strong style="color: {{ $scoreHex }};">{{ $readiness['label'] }}</strong></p>
        @else
            <p><strong>Not enough evidence</strong></p>
        @endif
        <p>{{ $readiness['explanation'] }}</p>
        @foreach ($readiness['components'] as $component)
            @php
                $componentBar = $component['score'] === null ? '#94a3b8' : ($component['score'] < 60 ? '#b91c1c' : ($component['score'] <= 90 ? '#92400e' : '#15803d'));
            @endphp
            <p><strong>{{ $component['label'] }}</strong> — {{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</p>
            <div class="bar-bg"><div class="bar" style="width: {{ $component['score'] === null ? 0 : min(100, max(0, (int) $component['score'])) }}%; background: {{ $componentBar }}"></div></div>
        @endforeach
        @if ($report->strengths)
            <h3>What's already working</h3>
            <ul>@foreach ($report->strengths as $strength)<li>{{ $strength }}</li>@endforeach</ul>
        @endif
        <p class="muted">{{ $readiness['disclaimer'] }}</p>
    </div>

    <div class="section">
        <h2>Key recommendations</h2>
        @forelse ($sortedOpportunities as $index => $opportunity)
            <div class="recommendation">
                <h3>{{ $index + 1 }}. {{ $opportunity['title'] }} <span class="badge {{ ($opportunity['requires_confirmation'] ?? false) ? 'needs' : 'ready' }}">{{ ($opportunity['requires_confirmation'] ?? false) ? 'Needs your input' : 'Prepared by Greplio' }}</span></h3>
                <p><strong>What I found:</strong> {{ $opportunity['observed'] }}</p>
                <p><strong>Why it matters:</strong> {{ $opportunity['why_it_matters'] }}</p>
                @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
                    <p><strong>What I prepared:</strong> {{ $opportunity['improvement'] }}</p>
                @endif
                <p><strong>How Greplio helps:</strong> {{ $opportunity['greplio_can_help'] ?? 'Greplio prepares and manages this with your approval.' }}</p>
            </div>
        @empty
            <p>No substantial immediate weakness was verified.</p>
        @endforelse
    </div>

    @if ($preparedCount > 0)
        <div class="section">
            <h2>Prepared improvements</h2>
            <p class="muted">Draft material prepared from this audit. Nothing is published until approved.</p>
            @if (filled(data_get($preparedWork, 'description.text')))
                <h3>Business description <span class="badge {{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'ready' : 'needs' }}">{{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'Ready for approval' : 'Needs confirmation' }}</span></h3>
                <p>{{ data_get($preparedWork, 'description.text') }}</p>
            @endif
            @if (filled(data_get($preparedWork, 'services')))
                <h3>Relevant services</h3>
                @foreach (data_get($preparedWork, 'services') as $service)
                    <p><strong>{{ $service['name'] }}</strong> — {{ $service['description'] ?? 'Needs confirmation' }}</p>
                @endforeach
            @endif
            @if (filled(data_get($preparedWork, 'google_posts')))
                <h3>Proposed Google posts</h3>
                @foreach (data_get($preparedWork, 'google_posts') as $post)
                    <p><strong>{{ $post['title'] }}</strong> — {{ $post['body'] }}</p>
                @endforeach
            @endif
            @if (filled(data_get($preparedWork, 'photo_shot_list')))
                <h3>Photography shot list</h3>
                <ul>@foreach (data_get($preparedWork, 'photo_shot_list') as $shot)<li>{{ $shot }}</li>@endforeach</ul>
            @endif
        </div>
    @endif

    @if ($growthPlan !== [])
        <div class="section">
            <h2>Prioritized 30-day growth plan</h2>
            <p class="muted">A practical first-month sequence based on this audit. Nothing is published until approved.</p>
            @foreach ($growthPlan as $week)
                <div class="recommendation">
                    <h3>Week {{ $week['week'] }} — {{ $week['title'] }}</h3>
                    <p>{{ $week['detail'] }}</p>
                    <p><strong>Who does it:</strong> {{ $week['owner'] }} · <strong>Why it matters:</strong> {{ $week['benefit'] }}</p>
                    <p class="muted">Needs: {{ $week['requires'] }}</p>
                </div>
            @endforeach
        </div>
    @endif

    @if ($confirmationRequests->isNotEmpty())
        <div class="section">
            <h2>Questions to finish your setup</h2>
            @foreach ($confirmationRequests as $request)
                <p><strong>{{ $request['topic'] }}</strong> — {{ $request['question'] }}</p>
            @endforeach
        </div>
    @endif

    <div class="section">
        <h2>Reviews and reputation</h2>
        @if ($reputation['rating'] !== null && $reputation['review_count'] !== null)
            <p>This business shows a Google rating of <strong>{{ $reputation['rating'] }} / 5</strong> across <strong>{{ $reputation['review_count'] }}</strong> reviews.</p>
        @else
            <p>Public rating and review information was not available.</p>
        @endif
        @if ($reviewsActivity['observed'])
            <h3>Recent review activity</h3>
            <p>Sampled recent reviews: <strong>{{ $reviewsActivity['sampled_count'] }}</strong> · Latest observed review: {{ $reviewsActivity['latest_review_age_days'] === null ? '—' : $reviewsActivity['latest_review_age_days'].' days ago' }} · Observed owner replies: {{ $reviewsActivity['observed_owner_replies'] }} of {{ $reviewsActivity['sampled_count'] }}</p>
            @foreach ($reviewsActivity['recent'] as $recentReview)
                <p><strong>{{ $recentReview['rating'] !== null ? $recentReview['rating'].'★' : 'Review' }}</strong>@if ($recentReview['date']) · {{ $recentReview['date'] }}@endif — “{{ $recentReview['text'] }}”</p>
                @if (filled($recentReview['owner_reply']))
                    <p class="muted">Owner reply: “{{ $recentReview['owner_reply'] }}”</p>
                @endif
            @endforeach
        @else
            <p class="muted">{{ $reviewsActivity['limitations'][0] ?? 'Recent review activity was not observed in this public data source.' }}</p>
        @endif
        @if ($reputation['review_growth_plan'] !== [])
            <h3>A neutral way to grow reviews</h3>
            <p class="muted">Google requires review requests to be neutral and never to select customers by expected sentiment.</p>
            <ol>@foreach ($reputation['review_growth_plan'] as $step)<li>{{ $step }}</li>@endforeach</ol>
        @endif
    </div>

    <div class="section">
        <h2>Posts and photos</h2>
        @if ($postActivity['observed'])
            <p>I observed <strong>{{ $postActivity['sampled_count'] }}</strong> recent public post(s){{ $postActivity['latest_post_age_days'] === null ? '' : ', the most recent about '.$postActivity['latest_post_age_days'].' day(s) ago' }}.</p>
            @foreach ($postActivity['recent'] as $post)
                @if (filled($post['date']))<p><strong>{{ $post['date'] }}</strong></p>@endif
                @if (filled($post['text']))<p>{{ $post['text'] }}</p>@endif
            @endforeach
        @else
            <p class="muted">{{ $postActivity['limitations'][0] ?? 'No recent public posts were observed.' }}</p>
        @endif
        @if ($postActivity['total_photos'] !== null)
            <p>This profile shows <strong>{{ $postActivity['total_photos'] }}</strong> public photo(s).</p>
        @endif
    </div>

    <div class="section">
        <h2>AI search visibility</h2>
        <p>{{ $aiVisibility['statement'] }}</p>
    </div>

    <div class="section">
        <h2>Audit methodology</h2>
        @if ($report->limitations)
            <ul>@foreach ($report->limitations as $limitation)<li>{{ $limitation }}</li>@endforeach</ul>
        @endif
        @if ($report->section_analysis)
            <h3>Technical coverage</h3>
            <table>
                <thead><tr><th>Section</th><th>Checked</th><th>Observed</th><th>Unknown</th><th>Confirmation</th></tr></thead>
                <tbody>
                    @foreach ($report->section_analysis as $section)
                        <tr><th>{{ $section['section'] }}</th><td>{{ $section['assessed'] }}</td><td>{{ $section['observed'] }}</td><td>{{ $section['unknown'] }}</td><td>{{ $section['needs_confirmation'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <div class="section keep-together">
        <h2>What could more customers mean for your business?</h2>
        <p>See how much additional revenue a few new customers could bring.</p>
        <table class="info-table">
            <tr><td>Average revenue per new customer</td><td>{{ number_format((float) $calculator['customer_value'], 2) }} {{ $presentation['market']['currency'] }}</td></tr>
            <tr><td>Additional customers per month (illustrative assumption)</td><td>{{ number_format((float) $calculator['customers'], 2) }}</td></tr>
            <tr><td>Estimated additional monthly revenue</td><td>{{ number_format($calculatorMonthly, 2) }} {{ $presentation['market']['currency'] }}</td></tr>
            <tr><td>Estimated additional annual revenue</td><td>{{ number_format($calculatorAnnual, 2) }} {{ $presentation['market']['currency'] }}</td></tr>
            <tr><td>Greplio subscription price</td><td>${{ number_format($aiPrice) }}/month per location</td></tr>
        </table>
        <p class="muted">This calculator uses your assumptions. It is an illustration of possible additional revenue, not a forecast or guarantee of customers, profit or ranking improvements.</p>
    </div>

    <div class="section">
        <h2>Greplio AI Manager</h2>
        <p>Greplio is a done-for-you Google Business Profile manager, planned at <strong>${{ number_format($aiPrice) }}/month per location</strong>. It prepares improvements, keeps watch on your profile and reviews, and only changes your profile after you approve.</p>

        @foreach ($aiFeatures as $feature)
            <div class="recommendation">
                <h3>{{ $feature['title'] }} — <span class="badge {{ ($feature['status'] ?? 'coming_soon') === 'live' ? 'ready' : (($feature['status'] ?? 'coming_soon') === 'partial' ? 'needs' : 'neutral') }}">{{ $featureStatus($feature['status'] ?? 'coming_soon') }}</span></h3>
                <p><strong>What:</strong> {{ $feature['what'] }}</p>
                <p><strong>Why:</strong> {{ $feature['why'] }}</p>
                @if (filled($feature['limitation'] ?? null) && ($feature['status'] ?? null) !== 'live')
                    <p class="muted">{{ $feature['limitation'] }}</p>
                @endif
            </div>
        @endforeach

        <p>{{ $trustStatement }}</p>
        <p><strong>Get started with Greplio.</strong> The ${{ number_format($aiPrice) }}/month AI Manager plan is not available to purchase yet. Getting started takes you to create your free Greplio account.</p>
    </div>
</body>
</html>
