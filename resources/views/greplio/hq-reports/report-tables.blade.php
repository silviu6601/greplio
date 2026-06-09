@php
    /** @var \App\Models\WeeklyReport $report */
    if (auth()->check() && \Filament\Facades\Filament::getTenant() !== null) {
        $report = app(\App\Services\Greplio\HqReportLocationScopeService::class)->reportForViewer(
            $report->loadMissing('tenant'),
            auth()->user(),
            \Filament\Facades\Filament::getTenant(),
        );
    }

    $metrics = $report->metrics ?? [];
    $profileMetrics = $metrics['profile_snapshot_metrics'] ?? [];
    $bestLocations = $metrics['best_performing_locations'] ?? [];
    $riskyLocations = $metrics['weakest_riskiest_locations'] ?? [];
    $ratingSource = ($metrics['current_public_rating'] ?? null) !== null ? __('Business Profile synced') : __('Local review data');
@endphp

<div class="space-y-6 text-sm text-gray-700 dark:text-gray-200">
    <div>
        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('HQ Report') }}</h2>
        <p>{{ $report->period_start?->toDateString() }} - {{ $report->period_end?->toDateString() }}</p>
        <p>{{ $report->summary_text ?: __('No reviews in selected period') }}</p>
    </div>

    <table class="w-full border-collapse text-left">
        <caption class="mb-2 text-left font-medium">{{ __('Summary Metrics') }}</caption>
        <tbody>
            @foreach ([
                __('New Reviews') => $metrics['total_new_reviews'] ?? 0,
                __('Average Rating') => number_format((float) ($metrics['average_rating'] ?? 0), 2),
                __('Unanswered Reviews') => $metrics['unanswered_reviews'] ?? 0,
                __('Risky Reviews') => $metrics['risky_reviews'] ?? 0,
                __('Open Risk Alerts') => $metrics['open_risk_alerts'] ?? 0,
                __('Drafts Need Approval') => $metrics['reply_drafts_needing_approval'] ?? 0,
            ] as $label => $value)
                <tr>
                    <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $label }}</th>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $value }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="w-full border-collapse text-left">
        <caption class="mb-2 text-left font-medium">{{ __('Business Profile Values') }}</caption>
        <tbody>
            <tr>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Rating Source') }}</th>
                <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $ratingSource }}</td>
            </tr>
            <tr>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Business Profile Rating') }}</th>
                <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $metrics['current_public_rating'] ?? __('No synced Business Profile data yet') }}</td>
            </tr>
            <tr>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Business Profile Review Count') }}</th>
                <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $metrics['public_review_count'] ?? __('Not available') }}</td>
            </tr>
            <tr>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Total Photos') }}</th>
                <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $metrics['total_photos'] ?? __('Not available') }}</td>
            </tr>
        </tbody>
    </table>

    <table class="w-full border-collapse text-left">
        <caption class="mb-2 text-left font-medium">{{ __('Location Ranking') }}</caption>
        <thead>
            <tr>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Location') }}</th>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Score') }}</th>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Avg Rating') }}</th>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('New Reviews') }}</th>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Risk Alerts') }}</th>
                <th class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ __('Profile Rating') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse (array_merge($bestLocations, $riskyLocations) as $location)
                <tr>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $location['location_name'] ?? __('Unknown') }}</td>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $location['score'] ?? '-' }}</td>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $location['average_rating'] ?? '-' }}</td>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $location['new_reviews'] ?? 0 }}</td>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $location['open_risk_alerts'] ?? 0 }}</td>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700">{{ $location['current_public_rating'] ?? __('Not available') }}</td>
                </tr>
            @empty
                <tr>
                    <td class="border border-gray-200 px-3 py-2 dark:border-gray-700" colspan="6">{{ __('No reviews in selected period') }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div>
        <h3 class="font-medium">{{ __('Recommended Actions') }}</h3>
        <ul class="list-disc pl-5">
            @forelse ($report->recommended_actions ?? [] as $action)
                <li>{{ $action }}</li>
            @empty
                <li>{{ __('No recommended actions yet') }}</li>
            @endforelse
        </ul>
    </div>
</div>
