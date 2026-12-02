<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 11px; line-height: 1.5; }
        h1 { font-size: 24px; margin: 0 0 4px; }
        h2 { font-size: 16px; margin: 18px 0 8px; color: #0f766e; }
        h3 { font-size: 13px; margin: 12px 0 4px; }
        p { margin: 3px 0; }
        ul { margin: 4px 0 8px 18px; padding: 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border-bottom: 1px solid #e5e7eb; padding: 6px; text-align: left; vertical-align: top; }
        .muted { color: #6b7280; }
        .callout { background: #ecfdf5; border: 1px solid #99f6e4; padding: 10px; margin: 12px 0; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <h1>Google Business Profile review</h1>
    <p><strong>{{ $report->business_name }}</strong></p>
    <p>{{ $report->address }}</p>
    <p class="muted">Observed {{ $report->observed_at?->format('j F Y, H:i T') }}. Public data only.</p>

    <div class="callout"><strong>What I found</strong><p>{{ $report->summary }}</p></div>

    <h2>Public overview</h2>
    <p>Category: {{ data_get($report->business_snapshot, 'category', 'Not observed') ?: 'Not observed' }}</p>
    <p>Rating: {{ data_get($report->business_snapshot, 'rating') ?? 'Not observed' }}</p>
    <p>Reviews: {{ data_get($report->business_snapshot, 'review_count') ?? 'Not observed' }}</p>
    <p>Website: {{ data_get($report->business_snapshot, 'website') ? 'Observed' : 'Not observed' }}</p>

    <h2>What is already working</h2>
    <ul>@foreach ($report->strengths ?? [] as $strength)<li>{{ $strength }}</li>@endforeach</ul>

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
        <p><strong>{{ $query['query'] }}</strong> — {{ $query['position'] ? 'sampled position '.$query['position'] : 'not observed within sampled depth' }}</p>
    @empty
        <p>No sampled Maps query result was available.</p>
    @endforelse

    <div class="page-break"></div>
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

    <div class="page-break"></div>
    <h2>Scope and limitations</h2>
    <ul>@foreach ($report->limitations ?? [] as $limitation)<li>{{ $limitation }}</li>@endforeach</ul>
    <p class="muted">Data sources: Google Maps public results sampled via DataForSEO. Positions are not universal rankings. This report does not claim ownership verification or access to private profile settings.</p>
</body>
</html>
