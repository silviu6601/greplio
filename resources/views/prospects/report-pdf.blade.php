<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 10.5px; line-height: 1.55; }
        .brand { border-bottom: 2px solid #0f766e; padding-bottom: 8px; margin-bottom: 16px; }
        .brand-mark { display: inline-block; width: 28px; height: 28px; line-height: 28px; text-align: center; border-radius: 8px; background: #0f766e; color: white; font-weight: bold; margin-right: 8px; }
        .brand-name { font-size: 18px; font-weight: bold; color: #0f172a; }
        .hero { background: #0f172a; color: white; border-radius: 12px; padding: 18px; margin-bottom: 14px; }
        .hero h1 { color: white; margin: 0; }
        .hero p { color: #cbd5e1; }
        h1 { font-size: 25px; margin: 0 0 4px; }
        h2 { font-size: 16px; margin: 18px 0 8px; color: #0f766e; }
        h3 { font-size: 13px; margin: 12px 0 4px; }
        p { margin: 3px 0; }
        ul { margin: 4px 0 8px 18px; padding: 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border-bottom: 1px solid #e5e7eb; padding: 6px; text-align: left; vertical-align: top; }
        .muted { color: #6b7280; }
        .callout { background: #ecfdf5; border-left: 4px solid #0f766e; padding: 11px; margin: 12px 0; }
        .metric { display: inline-block; width: 23%; vertical-align: top; margin-right: 1%; background: #f8fafc; border: 1px solid #e2e8f0; padding: 9px; }
        .metric strong { display: block; font-size: 18px; color: #0f172a; margin-top: 3px; }
        .bar-bg { background: #e2e8f0; height: 6px; border-radius: 3px; margin-top: 4px; }
        .bar { background: #0f766e; height: 6px; border-radius: 3px; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <div class="brand"><span class="brand-mark">G</span><span class="brand-name">Greplio</span> <span class="muted">{{ $report->audit_mode === 'connected' ? 'Google AI Manager' : 'Prospect Intelligence' }}</span></div>
    <div class="hero">
        <p>{{ $report->audit_mode === 'connected' ? 'CONNECTED GOOGLE BUSINESS PROFILE REVIEW' : 'PUBLIC GOOGLE BUSINESS PROFILE REVIEW' }}</p>
        <h1>{{ $report->business_name }}</h1>
        <p>{{ $report->address }}</p>
        <p class="muted">Observed {{ $report->observed_at?->format('j F Y, H:i T') }} · {{ $report->audit_mode === 'connected' ? 'Authorized Google data' : 'Public data only' }}</p>
    </div>

    <div class="callout"><strong>What I found</strong><p>{{ $report->summary }}</p></div>

    <h2>What is already working</h2>
    <ul>@foreach ($report->strengths ?? [] as $strength)<li>{{ $strength }}</li>@endforeach</ul>

    <h2>Priority opportunities</h2>
    @forelse ($report->opportunities ?? [] as $opportunity)
        <h3>{{ $opportunity['title'] }}</h3>
        <p><strong>Observed:</strong> {{ $opportunity['observed'] }}</p>
        <p><strong>Comparison:</strong> {{ $opportunity['comparison'] }}</p>
        <p><strong>Why it matters:</strong> {{ $opportunity['why_it_matters'] }}</p>
        <p><strong>What to improve:</strong> {{ $opportunity['improvement'] }}</p>
        <p><strong>How Greplio can help:</strong> {{ $opportunity['greplio_can_help'] }}</p>
    @empty
        <p>No substantial immediate public-profile weakness was verified.</p>
    @endforelse

    @if (data_get($report->competitor_comparison, 'competitors'))
        <h2>Nearby comparison</h2>
        <table>
            <thead><tr><th>Business</th><th>Category</th><th>Rating</th><th>Reviews</th><th>Best sampled</th></tr></thead>
            <tbody>
                <tr><th>{{ $report->business_name }}</th><td>{{ $report->category }}</td><td>{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</td><td>{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</td><td>Your listing</td></tr>
                @foreach (data_get($report->competitor_comparison, 'competitors') as $competitor)
                    <tr><th>{{ $competitor['name'] }}</th><td>{{ $competitor['category'] }}</td><td>{{ $competitor['rating'] ?? '—' }}</td><td>{{ $competitor['review_count'] ?? '—' }}</td><td>{{ $competitor['sampled_best_position'] ?? '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Sampled Maps visibility</h2>
    @forelse (data_get($report->search_visibility, 'queries', []) as $query)
        <p><strong>{{ $query['query'] }}</strong> — {{ $query['status'] === 'provider_failure' ? 'provider result unavailable; not treated as a ranking observation' : ($query['position'] ? 'sampled position '.$query['position'] : 'not observed within sampled depth') }}</p>
    @empty
        <p>No sampled Maps query result was available.</p>
    @endforelse

    <div class="page-break"></div>
    <h2>Business overview</h2>
    <div>
        <div class="metric">Category<strong>{{ data_get($report->business_snapshot, 'category', 'Not observed') ?: 'Not observed' }}</strong></div>
        <div class="metric">Rating<strong>{{ data_get($report->business_snapshot, 'rating') ?? '—' }}</strong><div class="bar-bg"><div class="bar" style="width: {{ min(100, max(0, ((float) (data_get($report->business_snapshot, 'rating') ?? 0) / 5) * 100)) }}%;"></div></div></div>
        <div class="metric">Reviews<strong>{{ data_get($report->business_snapshot, 'review_count') ?? '—' }}</strong></div>
        <div class="metric">Website<strong>{{ data_get($report->business_snapshot, 'website') ? 'Observed' : 'Not observed' }}</strong></div>
    </div>

    @if ($report->section_analysis)
        <h2>Expandable audit coverage</h2>
        <table>
            <thead><tr><th>Section</th><th>Assessed</th><th>Observed</th><th>Unknown</th><th>Confirmation</th></tr></thead>
            <tbody>
                @foreach ($report->section_analysis as $section)
                    <tr>
                        <th>{{ $section['section'] }}</th>
                        <td>{{ $section['assessed'] }}</td>
                        <td>{{ $section['observed'] }}</td>
                        <td>{{ $section['unknown'] }}</td>
                        <td>{{ $section['needs_confirmation'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="muted">Counts describe assessed definitions, not a profile quality score. Unknowns do not prove a private setting is missing.</p>
    @endif

    <div class="page-break"></div>
    <h2>Scope and limitations</h2>
    <ul>@foreach ($report->limitations ?? [] as $limitation)<li>{{ $limitation }}</li>@endforeach</ul>
    <p class="muted">{{ $report->audit_mode === 'connected' ? 'Data source: the authorized Google Business Profile read via bundle.social. No profile changes were made.' : 'Data sources: Google Maps public results sampled via DataForSEO. Positions are not universal rankings. This report does not claim ownership verification or access to private profile settings.' }}</p>
</body>
</html>
