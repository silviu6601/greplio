<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 10.5px; line-height: 1.5; }
        .brand { border-bottom: 2px solid #6523d0; padding-bottom: 8px; margin-bottom: 14px; }
        .brand-mark { display: inline-block; width: 26px; height: 26px; line-height: 26px; text-align: center; border-radius: 7px; background: #6523d0; color: white; font-weight: bold; margin-right: 8px; }
        .hero { background: #f1e9fc; color: #1e293b; border-radius: 12px; padding: 16px; margin-bottom: 14px; }
        .hero h1 { color: #0f172a; margin: 0; font-size: 23px; }
        .hero p { color: #334155; margin: 2px 0; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        h2 { font-size: 15px; margin: 18px 0 8px; color: #6523d0; }
        h3 { font-size: 12px; margin: 12px 0 4px; }
        p { margin: 3px 0; }
        ul, ol { margin: 4px 0 8px 18px; padding: 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border-bottom: 1px solid #e5e7eb; padding: 5px; text-align: left; vertical-align: top; }
        .muted { color: #6b7280; }
        .callout { background: #ecfdf5; border-left: 4px solid #6523d0; padding: 10px; margin: 10px 0; }
        .score { font-size: 30px; font-weight: bold; color: #6523d0; }
        .bar-bg { background: #e2e8f0; height: 6px; border-radius: 3px; margin-top: 3px; }
        .bar { background: #6523d0; height: 6px; border-radius: 3px; }
        h2 { page-break-after: avoid; }
        .page-break { page-break-before: always; }
        .badge { display: inline-block; padding: 1px 6px; border-radius: 999px; font-size: 9px; font-weight: bold; }
        .needs { background: #fef3c7; color: #92400e; }
        .ready { background: #d1fae5; color: #065f46; }
        .vis-box { border-radius: 10px; padding: 12px; margin: 10px 0; }
        .vis-score { font-size: 30px; font-weight: bold; }
    </style>
</head>
<body>
    <div class="brand"><span class="brand-mark">G</span><span class="brand-name">Greplio</span> <span class="muted">{{ $report->audit_mode === 'connected' ? 'Google AI Manager' : 'Growth Audit' }}</span></div>
    <div class="hero">
        <p>{{ $report->audit_mode === 'connected' ? 'CONNECTED GROWTH AUDIT' : 'PUBLIC GROWTH AUDIT' }}</p>
        <h1>{{ $report->business_name }}</h1>
        <p>{{ $report->address }}</p>
        <p class="muted">Observed {{ $report->observed_at?->format('j F Y, H:i T') }} · {{ $report->audit_mode === 'connected' ? 'Authorized Google data' : 'Public data only' }}</p>
        <table>
            <tr><td><strong>Category</strong></td><td>{{ $report->category ?: 'Not available' }}</td></tr>
            <tr><td><strong>Website</strong></td><td>{{ data_get($report->business_snapshot, 'website') ?: 'Not available' }}</td></tr>
            <tr><td><strong>Telephone</strong></td><td>{{ data_get($report->business_snapshot, 'phone') ?: 'Not available' }}</td></tr>
            <tr><td><strong>Google rating</strong></td><td>{{ data_get($report->business_snapshot, 'rating') ?? 'Not available' }}</td></tr>
            <tr><td><strong>Review count</strong></td><td>{{ data_get($report->business_snapshot, 'review_count') !== null ? number_format((int) data_get($report->business_snapshot, 'review_count')) : 'Not available' }}</td></tr>
        </table>
    </div>

    @php
        $readiness = app(\App\Services\Prospects\ProfileReadinessScore::class)->compute($report);
        $score = $readiness['score'];
        $scoreHex = $score === null ? '#64748b' : ($score < 60 ? '#dc2626' : ($score <= 90 ? '#d97706' : '#059669'));
    @endphp
    @php
        $localVisibility = app(\App\Services\Prospects\LocalVisibilityService::class)->computeForReport($report);
        $lvHex = $localVisibility['score'] === null ? '#64748b' : ($localVisibility['score'] < 60 ? '#dc2626' : ($localVisibility['score'] <= 90 ? '#d97706' : '#059669'));
    @endphp
    <div class="callout"><strong>What I found</strong><p>{{ $report->summary }}</p></div>
    @if ($localVisibility['sufficient_evidence'])
        <div class="vis-box" style="background: {{ $lvHex === '#dc2626' ? '#fef2f2' : ($lvHex === '#d97706' ? '#fffbeb' : ($lvHex === '#059669' ? '#ecfdf5' : '#f1f5f9')) }}; border-left: 4px solid {{ $lvHex }};">
            <strong style="color: {{ $lvHex }};">Local visibility: <span class="vis-score">{{ $localVisibility['score'] }}%</span></strong>
            <p>Top-three sampled Maps presence. {{ $localVisibility['top_three_observations'] }} of {{ $localVisibility['valid_observations'] }} valid observations appeared in positions 1–3.</p>
        </div>
    @else
        <div class="vis-box" style="background: #f1f5f9; border-left: 4px solid #64748b;">
            <strong>Local visibility: not enough evidence</strong>
        </div>
    @endif
    @if ($report->audit_mode === 'connected')
        <div class="callout"><strong>Activate AI Manager</strong><p>For $99/month per location, Greplio prepares the improvements, asks before any public change, and keeps this profile moving forward every month.</p></div>
    @endif

    @php
        $preparedWork = is_array($report->prepared_work) ? $report->prepared_work : [];
        if (isset($preparedWork['review_growth_plan']['steps']) && is_array($preparedWork['review_growth_plan']['steps'])) {
            $preparedWork['review_growth_plan']['steps'] = array_values(array_filter(
                $preparedWork['review_growth_plan']['steps'],
                fn ($step): bool => ! preg_match('/\b(ask|request|invite|encourage|solicit|target)\b.*\b(satisfied|happy|positive|only|best)\b/iu', (string) $step),
            ));
        }
    @endphp
    @if ($localVisibility['sufficient_evidence'])
        <h2>Ranking details</h2>
        <p>Average observed rank: {{ $localVisibility['average_observed_rank'] === null ? '—' : $localVisibility['average_observed_rank'] }} · Best rank: {{ $localVisibility['best_position'] ?? '—' }} · Top 10: {{ $localVisibility['top_ten_observations'] }}/{{ $localVisibility['valid_observations'] }} · Not found: {{ $localVisibility['not_found_within_sampled_depth'] }}</p>
        <p class="muted">{{ $localVisibility['disclaimer'] }}</p>
    @endif
    @if ($preparedWork)
        <h2>What Greplio has already prepared</h2>
        @if (filled(data_get($preparedWork, 'description.text')))
            <p><strong>Business description:</strong> {{ data_get($preparedWork, 'description.text') }} <span class="badge ready">{{ data_get($preparedWork, 'description.status') === 'ready_for_approval' ? 'Ready for approval' : 'Needs confirmation' }}</span></p>
        @endif
        @if (filled(data_get($preparedWork, 'services')))
            <h3>Relevant services</h3>
            @foreach (data_get($preparedWork, 'services') as $service)
                <p><strong>{{ $service['name'] }}</strong> — {{ $service['description'] }}</p>
            @endforeach
        @endif
        @if (filled(data_get($preparedWork, 'google_posts')))
            <h3>First Google posts</h3>
            @foreach (data_get($preparedWork, 'google_posts') as $post)
                <p><strong>{{ $post['title'] }}</strong> — {{ $post['body'] }}</p>
            @endforeach
        @endif
        @if (filled(data_get($preparedWork, 'photo_shot_list')))
            <h3>Photography shot list</h3>
            <ul>@foreach (data_get($preparedWork, 'photo_shot_list') as $shot)<li>{{ $shot }}</li>@endforeach</ul>
        @endif
        @if (filled(data_get($preparedWork, 'review_growth_plan.steps')))
            <h3>Review growth plan</h3>
            <ol>@foreach (data_get($preparedWork, 'review_growth_plan.steps') as $step)<li>{{ $step }}</li>@endforeach</ol>
        @endif
    @endif

    <h2>Profile optimization</h2>
    @if ($readiness['score'] !== null)
        <p><span class="score" style="color: {{ $scoreHex }}">{{ $readiness['score'] }}</span>/100 — <strong style="color: {{ $scoreHex }}">{{ $readiness['label'] }}</strong></p>
    @else
        <p><strong>Not enough evidence</strong></p>
    @endif
    <p>{{ $readiness['explanation'] }}</p>
    @foreach ($readiness['components'] as $component)
        <p><strong>{{ $component['label'] }}</strong> — {{ $component['score'] === null ? 'Not observed' : $component['score'].'%' }}</p>
        @php
            $componentBar = $component['score'] === null
                ? '#94a3b8'
                : ($component['score'] < 60 ? '#b91c1c' : ($component['score'] <= 90 ? '#92400e' : '#15803d'));
        @endphp
        <div class="bar-bg"><div class="bar" style="width: {{ $component['score'] === null ? 0 : min(100, max(0, (int) $component['score'])) }}%; background: {{ $componentBar }}"></div></div>
    @endforeach
    <p class="muted">{{ $readiness['disclaimer'] }}</p>

    <h2>What's already working</h2>
    <ul>@foreach ($report->strengths ?? [] as $strength)<li>{{ $strength }}</li>@endforeach</ul>

    <div class="page-break"></div>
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
    <h2>Priority opportunities</h2>
    @forelse ($sortedOpportunities as $opportunity)
        <h3>{{ $opportunity['title'] }} <span class="badge {{ ($opportunity['requires_confirmation'] ?? false) ? 'needs' : 'ready' }}">{{ ($opportunity['requires_confirmation'] ?? false) ? 'Needs your input' : 'I can prepare this' }}</span></h3>
        <p><strong>What I found:</strong> {{ $opportunity['observed'] }}</p>
        <p><strong>Why it matters:</strong> {{ $opportunity['why_it_matters'] }}</p>
        @if (filled($opportunity['improvement'] ?? null) && ($opportunity['improvement'] ?? null) !== 'Confirmation needed before any change is prepared.')
            <p><strong>What I prepared:</strong> {{ $opportunity['improvement'] }}</p>
        @endif
        <p><strong>How Greplio helps:</strong> {{ $opportunity['greplio_can_help'] ?? 'I can prepare and manage this with your approval.' }}</p>
    @empty
        <p>No substantial immediate weakness was verified.</p>
    @endforelse

    <h2>What nearby customers search for</h2>
    @forelse (data_get($report->search_visibility, 'queries', []) as $query)
        <p><strong>{{ $query['query'] }}</strong> — {{ $query['status'] === 'provider_failure' ? 'Not available right now.' : ($query['position'] ? 'Sampled position '.$query['position'] : 'Not observed in the sampled results.') }}</p>
    @empty
        <p>No sampled search data was available.</p>
    @endforelse

    @php
        $heatmap = data_get($report->search_visibility, 'heatmap');
    @endphp
    @if (filled(data_get($heatmap, 'points')))
        <h2>Nearby geographic visibility</h2>
        <p>Bounded coordinate scan for "{{ data_get($heatmap, 'keyword') }}" within {{ data_get($heatmap, 'radius_meters') }} metres. Sampled on {{ \Illuminate\Support\Str::limit(data_get($heatmap, 'observed_at'), 10, '') }}.</p>
        <table>
            <thead><tr><th>Latitude</th><th>Longitude</th><th>Sampled position</th></tr></thead>
            <tbody>
                @foreach (data_get($heatmap, 'points', []) as $point)
                    <tr>
                        <td>{{ $point['lat'] ?? '—' }}</td>
                        <td>{{ $point['lng'] ?? '—' }}</td>
                        <td>{{ ($point['status'] ?? '') === 'provider_failure' ? 'Not available' : (is_numeric($point['position'] ?? null) ? 'Position '.$point['position'] : 'Not observed') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="muted">This is a sampled snapshot, not a guarantee of future visibility.</p>
    @endif

    @if (data_get($report->search_demand, 'keywords'))
        <h2>What customers search for online</h2>
        <p class="muted">Country-level Google keyword estimates, not Google Business Profile impressions or guaranteed customers.</p>
        @foreach (collect(data_get($report->search_demand, 'keywords'))->sortByDesc('search_volume')->take(8) as $keyword)
            <p><strong>{{ $keyword['keyword'] }}</strong> — {{ is_numeric($keyword['search_volume']) ? number_format((int) $keyword['search_volume']).' monthly searches' : 'No volume estimate' }}</p>
        @endforeach
    @endif

    @if (data_get($report->competitor_comparison, 'competitors'))
        <h2>Nearby comparison</h2>
        <table>
            <thead><tr><th>Business</th><th>Rating</th><th>Reviews</th><th>Best sampled</th></tr></thead>
            <tbody>
                <tr><th>{{ $report->business_name }}</th><td>{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</td><td>{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</td><td>Your listing</td></tr>
                @foreach (data_get($report->competitor_comparison, 'competitors') as $competitor)
                    <tr><th>{{ $competitor['name'] }}</th><td>{{ $competitor['rating'] ?? '—' }}</td><td>{{ $competitor['review_count'] ?? '—' }}</td><td>{{ $competitor['sampled_best_position'] ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
        @php
            $yourRating = is_numeric(data_get($report->business_snapshot, 'rating')) ? (float) data_get($report->business_snapshot, 'rating') : null;
        @endphp
        <h3>Rating and review volume</h3>
        <table>
            <thead><tr><th>Business</th><th>Rating / 5</th><th>Reviews</th></tr></thead>
            <tbody>
                <tr><th>{{ $report->business_name }}</th><td>{{ $yourRating === null ? '—' : number_format($yourRating, 1) }}</td><td>{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</td></tr>
                @foreach (data_get($report->competitor_comparison, 'competitors') as $competitor)
                    <tr><th>{{ $competitor['name'] }}</th><td>{{ is_numeric($competitor['rating'] ?? null) ? number_format((float) $competitor['rating'], 1) : '—' }}</td><td>{{ $competitor['review_count'] ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="page-break"></div>
    <h2>What Greplio manages for $99/month</h2>
    <ul>
        <li>I prepare the exact description, services, posts and photography your profile needs, and only change it after you approve.</li>
        <li>I keep an eye on sampled local visibility, reviews and nearby competitors, and tell you what is worth working on next.</li>
        <li>You approve or pause my work at any time. I never publish posts, replies or profile changes without your go-ahead.</li>
    </ul>
    <p>Greplio is a done-for-you Google Business Profile manager at $99/month per location. I prepare the work and only make a change after you approve it.</p>

    <h2>Technical details</h2>
    @if ($report->section_analysis)
        <table>
            <thead><tr><th>Section</th><th>Checked</th><th>Observed</th><th>Unknown</th><th>Confirmation</th></tr></thead>
            <tbody>
                @foreach ($report->section_analysis as $section)
                    <tr><th>{{ $section['section'] }}</th><td>{{ $section['assessed'] }}</td><td>{{ $section['observed'] }}</td><td>{{ $section['unknown'] }}</td><td>{{ $section['needs_confirmation'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <ul>@foreach ($report->limitations ?? [] as $limitation)<li>{{ $limitation }}</li>@endforeach</ul>
</body>
</html>
