{{--
    Step 43 — printable Executive Business Review (roughly 2–4 pages).
    Deterministic: the stored facts snapshot is rendered as-is.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Executive Business Review') }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111827; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        h2 { font-size: 13px; margin: 16px 0 6px; }
        p { margin: 0 0 4px; }
        ul, ol { margin: 0 0 6px 16px; padding: 0; }
        li { margin-bottom: 3px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        th, td { border: 1px solid #d1d5db; padding: 5px; text-align: left; }
        th { background: #f3f4f6; }
        .muted { color: #6b7280; }
        .grid { width: 100%; }
        .grid td { border: 0; width: 25%; padding: 4px 6px; }
        .value { font-size: 15px; font-weight: bold; }
    </style>
</head>
<body>
    @php
        $meta = $review['meta'] ?? [];
        $period = $review['period'] ?? [];
        $portfolio = $review['portfolio_snapshot'] ?? [];
        $handled = $review['greplio_handled'] ?? [];
    @endphp

    <h1>{{ __('Executive Business Review') }}</h1>
    <p class="muted">
        {{ $report->tenant?->name }} · {{ $period['label'] ?? '' }}
        ({{ $period['start'] ?? '' }} – {{ $period['end'] ?? '' }}) · {{ $meta['window_label'] ?? '' }}
    </p>

    <h2>{{ __('Executive summary') }}</h2>
    <ul>
        @foreach (($review['executive_summary'] ?? []) as $line)
            <li>{{ $line }}</li>
        @endforeach
    </ul>

    <h2>{{ __('Portfolio snapshot') }}</h2>
    <table class="grid">
        <tr>
            <td>
                <div class="muted">{{ __('Average rating') }}</div>
                <div class="value">{{ $portfolio['average_rating'] !== null ? number_format((float) $portfolio['average_rating'], 2) : '—' }}</div>
            </td>
            <td>
                <div class="muted">{{ __('Total reviews') }}</div>
                <div class="value">{{ $portfolio['total_reviews'] !== null ? number_format((int) $portfolio['total_reviews']) : '—' }}</div>
            </td>
            <td>
                <div class="muted">{{ __('New reviews this period') }}</div>
                <div class="value">{{ $portfolio['new_reviews_period'] ?? '—' }}</div>
            </td>
            <td>
                <div class="muted">{{ __('Locations monitored') }}</div>
                <div class="value">{{ $portfolio['locations_monitored'] ?? '—' }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="muted">{{ __('Open customer issues') }}</div>
                <div class="value">{{ $portfolio['open_customer_issues'] ?? '—' }}</div>
            </td>
            <td>
                <div class="muted">{{ __('Profile issues') }}</div>
                <div class="value">{{ $portfolio['profile_issues'] ?? '—' }}</div>
            </td>
            <td>
                <div class="muted">{{ __('Needs your attention') }}</div>
                <div class="value">{{ $portfolio['needs_you'] ?? '—' }}</div>
            </td>
            <td>
                <div class="muted">{{ __('Ready for you') }}</div>
                <div class="value">{{ $portfolio['ready_for_you'] ?? '—' }}</div>
            </td>
        </tr>
    </table>

    @if (($review['what_changed'] ?? []) !== [])
        <h2>{{ __('What changed') }}</h2>
        <table>
            <thead>
                <tr>
                    <th>{{ __('What changed') }}</th>
                    <th>{{ __('Location') }}</th>
                    <th>{{ __('Current') }}</th>
                    <th>{{ __('Previous') }}</th>
                    <th>{{ __('Source') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($review['what_changed'] as $row)
                    <tr>
                        <td>{{ $row['what_changed'] }}</td>
                        <td>{{ $row['location'] }}</td>
                        <td>{{ $row['current_state'] }}</td>
                        <td>{{ $row['previous_state'] ?? __('No prior value') }}</td>
                        <td>{{ $row['source'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if (($handled['categories'] ?? []) !== [])
        <h2>{{ __('What Greplio handled') }}</h2>
        <ul>
            @foreach ($handled['categories'] as $row)
                <li>{{ $row['example'] ?? $row['activity_type'] }} — {{ $row['count'] }}</li>
            @endforeach
        </ul>
    @endif

    @if (($review['needs_you'] ?? []) !== [])
        <h2>{{ __('Needs your attention') }}</h2>
        <ul>
            @foreach ($review['needs_you'] as $item)
                <li><strong>{{ $item['location'] }}</strong> — {{ $item['what'] }}. {{ $item['why'] }}</li>
            @endforeach
        </ul>
    @endif

    @if (($review['ready_for_you'] ?? []) !== [])
        <h2>{{ __('Ready for you') }}</h2>
        <ul>
            @foreach ($review['ready_for_you'] as $item)
                <li><strong>{{ $item['location'] }}</strong> — {{ $item['what'] }}. {{ $item['why'] }}</li>
            @endforeach
        </ul>
    @endif

    @if (($review['location_comparison'] ?? []) !== [])
        <h2>{{ __('Location comparison') }}</h2>
        <table>
            <thead>
                <tr>
                    <th>{{ __('Location') }}</th>
                    <th>{{ __('Rating') }}</th>
                    <th>{{ __('Reviews') }}</th>
                    <th>{{ __('New reviews') }}</th>
                    <th>{{ __('Customer issues') }}</th>
                    <th>{{ __('Profile issues') }}</th>
                    <th>{{ __('Needs you') }}</th>
                    <th>{{ __('Ready') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($review['location_comparison'] as $row)
                    <tr>
                        <td>{{ $row['location_name'] }}</td>
                        <td>{{ $row['rating'] !== null ? number_format((float) $row['rating'], 2) : '—' }}</td>
                        <td>{{ $row['total_reviews'] !== null ? number_format((int) $row['total_reviews']) : '—' }}</td>
                        <td>{{ $row['new_reviews_period'] }}</td>
                        <td>{{ $row['open_customer_issues'] }}</td>
                        <td>{{ $row['profile_issues'] }}</td>
                        <td>{{ $row['needs_attention_count'] }}</td>
                        <td>{{ $row['ready_count'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if (($review['focus_next'] ?? []) !== [])
        <h2>{{ __('Focus next') }}</h2>
        <ol>
            @foreach ($review['focus_next'] as $item)
                <li><strong>{{ $item['what'] }}</strong> — {{ $item['location'] }}. {{ $item['why'] }}</li>
            @endforeach
        </ol>
    @endif

    <p class="muted">
        {{ __('Every statement resolves to persisted Greplio evidence. Greplio does not claim to have created reviews, increased revenue or improved rankings.') }}
    </p>
</body>
</html>
