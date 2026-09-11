<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ ($facts['period_label'] ?? 'Monthly') . ' Greplio review' }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 12px; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        h2 { font-size: 14px; margin: 18px 0 6px; border-bottom: 1px solid #e5e7eb; padding-bottom: 4px; }
        .meta { color: #6b7280; font-size: 11px; margin-bottom: 10px; }
        .sample { border: 1px solid #f59e0b; background: #fffbeb; color: #92400e; padding: 6px 8px; margin-bottom: 10px; font-size: 11px; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; vertical-align: top; padding: 4px 6px; }
        ul { margin: 4px 0 0 14px; padding: 0; }
        li { margin-bottom: 2px; }
        .muted { color: #6b7280; }
        .grid td { width: 25%; }
    </style>
</head>
<body>
    @if (($facts['sample_data'] ?? false) === true)
        <div class="sample">SAMPLE DATA — synthetic demo monthly review. No external actions or notifications were sent.</div>
    @endif

    <h1>{{ __('Monthly Greplio value review') }}</h1>
    <p class="meta">
        {{ $facts['period_label'] ?? '' }} ·
        {{ $facts['period_start'] ?? '' }} – {{ $facts['period_end'] ?? '' }} ·
        {{ __('Generated') }} {{ $review->generated_at?->toDateTimeString() }}
    </p>

    <h2>{{ __('Executive summary') }}</h2>
    <table class="grid">
        <tr>
            <td>
                <strong>{{ __('Greplio found') }}</strong>
                <ul>
                    @forelse (($facts['executive_summary']['found'] ?? []) as $row)
                        <li>{{ $row }}</li>
                    @empty
                        <li class="muted">{{ __('Nothing material') }}</li>
                    @endforelse
                </ul>
            </td>
            <td>
                <strong>{{ __('Greplio prepared') }}</strong>
                <ul>
                    @forelse (($facts['executive_summary']['prepared'] ?? []) as $row)
                        <li>{{ $row }}</li>
                    @empty
                        <li class="muted">{{ __('Nothing new') }}</li>
                    @endforelse
                </ul>
            </td>
            <td>
                <strong>{{ __('Your team completed') }}</strong>
                <ul>
                    @forelse (($facts['executive_summary']['completed'] ?? []) as $row)
                        <li>{{ $row }}</li>
                    @empty
                        <li class="muted">{{ __('None recorded') }}</li>
                    @endforelse
                </ul>
            </td>
            <td>
                <strong>{{ __('Still needs attention') }}</strong>
                <ul>
                    @forelse (($facts['executive_summary']['needs_attention'] ?? []) as $row)
                        <li>{{ $row }}</li>
                    @empty
                        <li class="muted">{{ __('Nothing needs you') }}</li>
                    @endforelse
                </ul>
            </td>
        </tr>
    </table>

    <h2>{{ __('What Greplio watched') }}</h2>
    <p>{{ str((string) ($facts['summary_text'] ?? ''))->before("\n")->toString() }}</p>
    <ul>
        <li>{{ __('Locations monitored') }}: {{ $facts['monitoring']['locations_monitored'] ?? 0 }} / {{ $facts['monitoring']['locations_expected'] ?? 0 }}</li>
        <li>{{ __('Days with confirmed monitoring') }}: {{ $facts['monitoring']['covered_days'] ?? 0 }} / {{ $facts['monitoring']['period_days'] ?? 0 }}</li>
        @if (($facts['monitoring']['interrupted'] ?? false) === true)
            <li>{{ __('Monitoring interruptions') }}: {{ $facts['monitoring']['interruption_days'] ?? 0 }} {{ __('day(s)') }}</li>
        @endif
    </ul>

    <h2>{{ __('Reputation') }}</h2>
    <ul>
        @php $owner = $facts['reputation']['owner_metrics'] ?? []; @endphp
        @if (($owner['available'] ?? false) === true)
            <li>{{ __('Google rating') }}: {{ $owner['rating_start'] ?? '—' }} → {{ $owner['rating_end'] ?? '—' }}</li>
            <li>{{ __('Total reviews') }}: {{ $owner['review_count_start'] ?? '—' }} → {{ $owner['review_count_end'] ?? '—' }}</li>
        @else
            <li class="muted">{{ __('Google profile metrics unavailable this month') }}</li>
        @endif
        <li>{{ __('New reviews this month') }}: {{ $facts['reputation']['new_reviews'] ?? 0 }} ({{ $facts['reputation']['important_reviews'] ?? 0 }} {{ __('important') }})</li>
        <li>{{ __('Reply drafts prepared') }}: {{ $facts['reputation']['replies_prepared'] ?? 0 }} · {{ __('approved') }}: {{ $facts['reputation']['replies_approved'] ?? 0 }}</li>
    </ul>

    <h2>{{ __('Google profile health') }}</h2>
    <ul>
        <li>{{ __('Issues found') }}: {{ $facts['profile_health']['issues_found'] ?? 0 }} · {{ __('resolved') }}: {{ $facts['profile_health']['issues_resolved'] ?? 0 }} · {{ __('open') }}: {{ $facts['profile_health']['issues_open'] ?? 0 }}</li>
        @if (filled($facts['profile_health']['current_issue'] ?? null))
            <li>{{ __('Current issue') }}: {{ $facts['profile_health']['current_issue'] }}</li>
        @endif
    </ul>

    <h2>{{ __('Google Posts') }}</h2>
    <ul>
        <li>{{ __('Prepared') }}: {{ $facts['google_posts']['prepared'] ?? 0 }} · {{ __('approved') }}: {{ $facts['google_posts']['approved'] ?? 0 }} · {{ __('published') }}: {{ $facts['google_posts']['published'] ?? 0 }} · {{ __('failed') }}: {{ $facts['google_posts']['failed'] ?? 0 }}</li>
    </ul>

    @if (($facts['local_visibility'] ?? null) !== null)
        <h2>{{ __('Local visibility') }}</h2>
        <ul>
            <li>{{ __('Observations') }}: {{ $facts['local_visibility']['observations'] ?? 0 }} · {{ __('locations covered') }}: {{ $facts['local_visibility']['locations_covered'] ?? 0 }} · {{ __('gaps observed') }}: {{ $facts['local_visibility']['gaps_observed'] ?? 0 }}</li>
        </ul>
    @endif

    @if (($facts['outcomes'] ?? null) !== null)
        <h2>{{ __('Results observed') }}</h2>
        <ul>
            <li>{{ __('Resolved and stable') }}: {{ $facts['outcomes']['resolved_stable'] ?? 0 }} · {{ __('improving') }}: {{ $facts['outcomes']['improving'] ?? 0 }} · {{ __('follow-up due') }}: {{ $facts['outcomes']['follow_up_due'] ?? 0 }}</li>
            <li class="muted">{{ __('Observed after action — causality not claimed.') }}</li>
        </ul>
    @endif

    <h2>{{ __('Needs you') }}</h2>
    <p>{{ $facts['needs_you']['priority_title'] ?? __('Nothing needs you right now') }}</p>

    <h2>{{ __('Greplio operational health') }}</h2>
    <ul>
        @forelse (($facts['operational_health']['items'] ?? []) as $item)
            <li>{{ $item['label'] ?? '' }} — {{ $item['detail'] ?? '' }}</li>
        @empty
            <li class="muted">{{ __('No operational issues recorded.') }}</li>
        @endforelse
    </ul>

    <h2>{{ __('Next month') }}</h2>
    <p>{{ $facts['next_month']['priority_title'] ?? __('Greplio keeps monitoring.') }}</p>

    <p class="muted">
        {{ __('Greplio reports what it observed, prepared and completed. It never claims revenue, ranking or rating improvements caused by its work.') }}
    </p>
</body>
</html>
