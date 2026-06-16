<x-filament-panels::page>
    @php
        $data = $this->overviewData();
        $dashboardOnboarding = $this->dashboardOnboarding();
        $atRiskScorecards = $this->atRiskLocationScorecards();
        $stats = $data['stats'];
        $metadata = $data['metadata'];
        $activity = $data['review_activity_over_time'];
        $locationRows = $data['locations'];
        $ratingDistribution = $data['rating_distribution'];
        $riskDistribution = $data['risk_distribution'];
        $chartWidth = 720;
        $chartHeight = 220;
        $plotLeft = 44;
        $plotRight = 20;
        $plotTop = 18;
        $plotBottom = 34;
        $plotWidth = $chartWidth - $plotLeft - $plotRight;
        $plotHeight = $chartHeight - $plotTop - $plotBottom;
        $activityMax = max(collect($activity)->pluck('review_count')->all() ?: [0]);
        $xFor = fn (int $index, int $count): float => $plotLeft + ($count <= 1 ? $plotWidth / 2 : ($index / max(1, $count - 1)) * $plotWidth);
        $yFor = fn (int $value, int $max): float => $plotTop + (($max - $value) / max(1, $max)) * $plotHeight;
        $activityPoints = collect($activity)
            ->map(fn (array $row, int $index): string => round($xFor($index, count($activity)), 2).','.round($yFor((int) $row['review_count'], max(1, $activityMax)), 2))
            ->implode(' ');
        $profileStatusLabel = match ($stats['profile_sync_status']) {
            'synced' => __('Synced'),
            'needs_attention' => __('Needs attention'),
            'no_locations' => __('No locations'),
            default => __('Waiting for sync'),
        };
        $kpiCards = [
            [
                'label' => __('Google rating'),
                'value' => $stats['canonical_average_rating'] === null ? __('Waiting for Business Profile sync') : number_format((float) $stats['canonical_average_rating'], 2),
                'subtitle' => __('From latest Business Profile sync'),
                'source' => __('Business Profile snapshot'),
                'tooltip' => __('Uses the latest synced Google Business Profile rating, not only recently imported reviews.'),
            ],
            [
                'label' => __('Google total reviews'),
                'value' => $metadata['data_source'] === 'no_data' ? __('Waiting for sync') : number_format((int) $stats['canonical_total_reviews']),
                'subtitle' => __('From latest Business Profile sync'),
                'source' => __('Business Profile snapshot'),
                'tooltip' => __('Uses the total review count from the latest Business Profile sync.'),
            ],
            ['label' => __('New reviews'), 'value' => $stats['new_reviews_in_period'], 'subtitle' => __('Synced during selected period'), 'source' => __('Synced reviews'), 'tooltip' => __('Reviews imported during the selected period.')],
            ['label' => __('Unanswered reviews'), 'value' => $stats['unanswered_reviews'], 'subtitle' => __('Needs owner response'), 'source' => __('Synced reviews'), 'tooltip' => __('Reviews without an owner response in synced data.')],
            ['label' => __('Open risk alerts'), 'value' => $stats['open_risk_alerts'], 'subtitle' => __('Needs fast attention'), 'source' => __('Synced reviews'), 'tooltip' => __('Reviews or issues that may need fast attention.')],
            ['label' => __('Pending reply drafts'), 'value' => $stats['pending_reply_drafts'], 'subtitle' => __('Requires human review'), 'source' => __('Draft'), 'tooltip' => __('AI-assisted drafts waiting for human review.')],
            ['label' => __('Open staff tasks'), 'value' => $stats['open_staff_tasks'], 'subtitle' => __('Assigned follow-up work'), 'source' => __('Staff tasks'), 'tooltip' => __('Tasks appear when Greplio finds follow-up work or when your team creates tasks.')],
            ['label' => __('Profile sync status'), 'value' => $profileStatusLabel, 'subtitle' => __('Official profile data'), 'source' => __('Business Profile snapshot'), 'tooltip' => __('Shows whether profile data was imported successfully.')],
        ];
        $largestProfileReviews = max(collect($locationRows)->pluck('profile_review_count')->filter()->all() ?: [0]);
        $ratingDistributionTotal = array_sum($ratingDistribution);
        $riskDistributionTotal = array_sum($riskDistribution);
        $onboardingProgressPercent = $dashboardOnboarding === null ? 0 : max(0, min(100, (int) $dashboardOnboarding['percent']));
    @endphp

    <div class="space-y-6">
        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Welcome') }}</p>
            <h2 class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ __('What needs attention today?') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('Greplio monitors your accessible locations, surfaces review risks, prepares draft replies, and keeps profile growth work visible.') }}
            </p>
            @if ($metadata['data_source'] === 'no_data')
                <p class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 ring-1 ring-amber-700/10 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20">
                    {{ __('Greplio starts working after setup begins. Connect or sync a Google Business Profile to show rating, review count, risks, and growth opportunities.') }}
                </p>
            @endif
        </section>

        <section class="rounded-lg border border-amber-300 bg-amber-50/70 p-5 shadow-sm ring-1 ring-amber-200 dark:border-amber-400/30 dark:bg-amber-500/10 dark:ring-amber-400/20" data-greplio-dashboard-start-here data-greplio-getting-started-full-width>
            <div class="flex flex-col gap-5 lg:flex-row lg:items-start lg:justify-between">
                <div class="flex gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700 ring-1 ring-amber-200 dark:bg-amber-400/15 dark:text-amber-200 dark:ring-amber-300/20" data-attention-icon>
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5" />
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-amber-800 dark:text-amber-200">{{ __('Getting started') }}</p>
                        <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ __('Finish setting up Greplio') }}</h2>
                        <p class="mt-2 max-w-3xl text-sm text-gray-700 dark:text-gray-300">
                            {{ __('Complete these steps to start monitoring reviews, risks, profile performance, replies, and growth opportunities.') }}
                        </p>
                    </div>
                </div>

                <div class="shrink-0 rounded-lg bg-white/80 p-3 text-sm text-gray-700 ring-1 ring-amber-200 dark:bg-gray-950/40 dark:text-gray-200 dark:ring-amber-400/20">
                    @if ($dashboardOnboarding !== null)
                        <div class="font-medium">
                            {{ __('Setup progress: :completed of :total complete / :percent%', [
                                'completed' => $dashboardOnboarding['completed'],
                                'total' => $dashboardOnboarding['total'],
                                'percent' => $onboardingProgressPercent,
                            ]) }}
                        </div>
                        <div class="mt-1">{{ __('Next step: :step', ['step' => $dashboardOnboarding['next_label']]) }}</div>
                    @else
                        <div class="font-medium">{{ __('Setup progress: waiting for workspace access') }}</div>
                    @endif
                </div>
            </div>

            @if ($dashboardOnboarding !== null)
                <div class="mt-5">
                    <div class="h-2 rounded-full bg-white ring-1 ring-amber-200 dark:bg-gray-900 dark:ring-amber-400/20" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $onboardingProgressPercent }}" data-dashboard-setup-progress="{{ $onboardingProgressPercent }}">
                        <div class="h-2 rounded-full bg-amber-600 dark:bg-amber-400" style="width: {{ $onboardingProgressPercent }}%; min-width: {{ $onboardingProgressPercent > 0 && $onboardingProgressPercent < 100 ? '0.5rem' : '0' }}"></div>
                    </div>
                </div>

                <ol class="mt-5 grid gap-3 lg:grid-cols-3">
                    @foreach ($dashboardOnboarding['steps'] as $step)
                        <li class="rounded-lg border p-3 {{ $step['completed'] ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-400/20 dark:bg-emerald-500/10 dark:text-emerald-100' : ($step['current'] ? 'border-amber-300 bg-white text-gray-950 shadow-sm dark:border-amber-400/30 dark:bg-gray-950 dark:text-white' : 'border-gray-200 bg-white/70 text-gray-700 dark:border-gray-800 dark:bg-gray-950/40 dark:text-gray-300') }}">
                            <div class="flex items-start gap-3">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-semibold {{ $step['completed'] ? 'bg-emerald-600 text-white' : ($step['current'] ? 'bg-amber-600 text-white dark:bg-amber-400 dark:text-gray-950' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300') }}">
                                    @if ($step['completed'])
                                        <x-filament::icon icon="heroicon-o-check" class="h-4 w-4" />
                                    @else
                                        {{ $step['number'] }}
                                    @endif
                                </span>
                                <div class="min-w-0">
                                    <div class="text-sm font-medium">{{ $step['label'] }}</div>
                                    <div class="mt-1 text-xs {{ $step['completed'] ? 'text-emerald-700 dark:text-emerald-200' : ($step['current'] ? 'text-amber-700 dark:text-amber-200' : 'text-gray-500 dark:text-gray-400') }}">
                                        {{ $step['completed'] ? __('Complete') : ($step['current'] ? __('Next step') : __('Pending')) }}
                                    </div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="mt-5 rounded-md bg-white px-3 py-2 text-sm text-gray-700 ring-1 ring-amber-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-amber-400/20">
                    {{ __('Greplio starts working after setup begins.') }}
                </p>
            @endif

            <div class="mt-5 flex flex-wrap gap-3">
                <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                    {{ __('Open setup guide') }}
                </a>
                <a href="{{ \App\Filament\Dashboard\Pages\GreplioDocumentation::getUrl() }}" class="inline-flex items-center rounded-md border border-amber-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-800 hover:bg-amber-50 dark:border-amber-400/30 dark:bg-gray-950 dark:text-gray-100 dark:hover:bg-amber-400/10">
                    {{ __('Learn how Greplio works') }}
                </a>
            </div>
        </section>

        <section class="grid gap-4 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-what-needs-attention>
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('What needs attention') }}</p>
                <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Action queue') }}</h2>
                <div class="mt-3 space-y-2">
                    @forelse ($data['what_needs_attention'] as $item)
                        <div class="flex items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['source'] }}</p>
                            </div>
                            <span class="text-lg font-semibold text-gray-950 dark:text-white">{{ $item['value'] }}</span>
                        </div>
                    @empty
                        <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                            {{ __('No open risk alerts. Greplio will flag reviews that may need attention.') }}
                        </p>
                    @endforelse
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-recent-reviews-table>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Recent synced reviews') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Rows come from synced reviews, not the official profile-level aggregate rating.') }}</p>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-gray-800">
                                <th class="py-2 pr-3">{{ __('Date') }}</th>
                                <th class="py-2 pr-3">{{ __('Location') }}</th>
                                <th class="py-2 pr-3">{{ __('Rating') }}</th>
                                <th class="py-2 pr-3">{{ __('Review excerpt') }}</th>
                                <th class="py-2 pr-3">{{ __('Status') }}</th>
                                <th class="py-2 pr-3">{{ __('Risk') }}</th>
                                <th class="py-2 pr-3">{{ __('Reply draft status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($data['recent_reviews'] as $review)
                                <tr class="border-b border-gray-100 dark:border-gray-800">
                                    <td class="py-2 pr-3">{{ $review['reviewed_at'] ? \Illuminate\Support\Carbon::parse($review['reviewed_at'])->toDateString() : __('Unknown') }}</td>
                                    <td class="py-2 pr-3">{{ $review['location'] }}</td>
                                    <td class="py-2 pr-3">{{ $review['rating'] }}</td>
                                    <td class="py-2 pr-3">{{ $review['excerpt'] }}</td>
                                    <td class="py-2 pr-3">{{ $review['is_answered'] ? __('Answered') : __('Unanswered') }}</td>
                                    <td class="py-2 pr-3">{{ $review['is_risky'] ? __('Needs attention') : __('Normal') }}</td>
                                    <td class="py-2 pr-3">{{ __('Drafts require human review') }}</td>
                                </tr>
                            @empty
                                <tr><td class="py-3 text-gray-500" colspan="7">{{ __('Reviews appear after the first review sync completes.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-scorecards-overview>
            <div class="flex flex-col gap-1">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Location scorecards') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Top accessible locations needing attention.') }}</p>
            </div>

            @if ($atRiskScorecards === [])
                <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                    {{ __('No at-risk locations in your accessible locations.') }}
                </p>
            @else
                <div class="mt-4 grid gap-3 lg:grid-cols-3">
                    @foreach ($atRiskScorecards as $scorecard)
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $scorecard['location_name'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Score :score', ['score' => $scorecard['score']]) }}</div>
                                </div>
                                <span class="shrink-0 rounded-full bg-amber-50 px-2 py-1 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20">
                                    {{ __($scorecard['health_label']) }}
                                </span>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-2 text-xs">
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Open risk') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $scorecard['metrics']['risky_reviews_open'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Overdue tasks') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $scorecard['metrics']['overdue_tasks'] }}</dd>
                                </div>
                            </dl>
                            @if ($scorecard['action_url'] !== null)
                                <a href="{{ $scorecard['action_url'] }}" class="mt-3 inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                                    {{ __('Open location') }}
                                </a>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="grid gap-3 md:grid-cols-4">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="period" aria-label="{{ __('Period') }}">
                        <option value="weekly">{{ __('Weekly') }}</option>
                        <option value="monthly">{{ __('Monthly') }}</option>
                        <option value="custom">{{ __('Custom') }}</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="date_from" aria-label="{{ __('From') }}" />
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="date_until" aria-label="{{ __('Until') }}" />
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="location_id" aria-label="{{ __('Location') }}">
                        <option value="">{{ __('All locations') }}</option>
                        @foreach ($this->locationOptions() as $locationId => $locationName)
                            <option value="{{ $locationId }}">{{ $locationName }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Date range affects activity, new reviews, trends, alerts, tasks, and recent review lists. It does not change the current Google rating or total Google reviews unless historical profile snapshots are explicitly shown.') }}
            </p>
        </section>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-4" data-overview-kpi-cards>
            @foreach ($kpiCards as $card)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" title="{{ $card['tooltip'] }}">
                    <div class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                    <div class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $card['subtitle'] }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</div>
                </div>
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="review-trend-line" data-chart-type="line">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reviews over time') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Line chart from synced review rows in the selected period.') }}</p>
                @if ($metadata['enough_trend_data'] && $activityMax > 0)
                    <div class="mt-4 overflow-x-auto">
                        <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Reviews over time') }}">
                            @foreach ([0, $activityMax] as $tick)
                                @php $tickY = $yFor((int) $tick, max(1, $activityMax)); @endphp
                                <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                                <text x="12" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                            @endforeach
                            <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                            @foreach ($activity as $index => $row)
                                <circle cx="{{ $xFor($index, count($activity)) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="#0f766e">
                                    <title>{{ $row['label'] }}: {{ __('reviews') }} {{ $row['review_count'] }}</title>
                                </circle>
                            @endforeach
                        </svg>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Trends appear after Greplio has multiple days of data.') }}
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="location-performance-bar" data-chart-type="bar">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Location performance') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Horizontal bar comparison of Google total reviews by location from Business Profile snapshots.') }}</p>
                <div class="mt-4 space-y-3">
                    @forelse ($locationRows as $location)
                        <div>
                            <div class="mb-1 flex justify-between gap-3 text-sm">
                                <span class="truncate text-gray-700 dark:text-gray-200">{{ $location['location'] }}</span>
                                <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $location['profile_review_count'] ?? __('Waiting for sync') }}</span>
                            </div>
                            <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                <div class="h-2 rounded-full bg-teal-600" style="width: {{ $largestProfileReviews > 0 && $location['profile_review_count'] !== null ? max(4, ((int) $location['profile_review_count'] / $largestProfileReviews) * 100) : 0 }}%"></div>
                            </div>
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">{{ __('Connect a location to compare performance.') }}</p>
                    @endforelse
                </div>
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="rating-distribution-donut" data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google rating distribution') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Simple part-to-whole distribution from Business Profile snapshot data when available.') }}</p>
                @if ($metadata['enough_distribution_data'])
                    <div class="mt-4 space-y-3">
                        @foreach ($ratingDistribution as $stars => $count)
                            <div>
                                <div class="mb-1 flex justify-between text-sm">
                                    <span>{{ $stars }} {{ __('star') }}</span>
                                    <span>{{ $count }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    <div class="h-2 rounded-full bg-yellow-500" style="width: {{ $ratingDistributionTotal > 0 ? max(4, ($count / $ratingDistributionTotal) * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Rating distribution appears when the profile sync includes distribution data.') }}
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="alert-severity-distribution" data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Alert severity split') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Simple distribution of open risk alert severity.') }}</p>
                @if ($riskDistributionTotal > 0)
                    <div class="mt-4 space-y-3">
                        @foreach ($riskDistribution as $severity => $count)
                            <div>
                                <div class="mb-1 flex justify-between text-sm">
                                    <span>{{ str($severity)->headline() }}</span>
                                    <span>{{ $count }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    <div class="h-2 rounded-full bg-red-500" style="width: {{ max(4, ($count / $riskDistributionTotal) * 100) }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                        {{ __('No open risk alerts. Greplio will flag reviews that may need attention.') }}
                    </p>
                @endif
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-seo-opportunity-summary>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('SEO opportunities') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Suggestions are advisory and require review before publishing.') }}</p>
            <dl class="mt-4 grid gap-3 md:grid-cols-3">
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium uppercase text-gray-500">{{ __('Open SEO suggestions') }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $stats['open_seo_suggestions'] }}</dd>
                </div>
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium uppercase text-gray-500">{{ __('Upcoming SEO opportunities') }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $stats['upcoming_seo_opportunities'] }}</dd>
                </div>
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium uppercase text-gray-500">{{ __('High priority SEO suggestions') }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $stats['high_priority_seo_suggestions'] }}</dd>
                </div>
            </dl>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-profile-status-table>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Sources / Profile') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Google only. Profile rating and total reviews come from the latest Business Profile snapshot.') }}</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm" data-location-ranking-grid>
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3">{{ __('Profile rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Profile total reviews') }}</th>
                            <th class="py-2 pr-3">{{ __('Last profile sync') }}</th>
                            <th class="py-2 pr-3">{{ __('Last review sync') }}</th>
                            <th class="py-2 pr-3">{{ __('Review link present') }}</th>
                            <th class="py-2 pr-3">{{ __('Profile health/status') }}</th>
                            <th class="py-2 pr-3">{{ __('Open SEO suggestions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($locationRows as $location)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3 font-medium text-gray-950 dark:text-white">{{ $location['location'] }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_rating'] === null ? __('Waiting for sync') : number_format((float) $location['profile_rating'], 2) }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_review_count'] ?? __('Waiting for sync') }}</td>
                                <td class="py-2 pr-3">{{ $location['last_profile_snapshot_at'] ? \Illuminate\Support\Carbon::parse($location['last_profile_snapshot_at'])->toDateTimeString() : __('Waiting for sync') }}</td>
                                <td class="py-2 pr-3">{{ $location['last_review_sync'] ? \Illuminate\Support\Carbon::parse($location['last_review_sync'])->toDateTimeString() : __('Reviews appear after review sync completes.') }}</td>
                                <td class="py-2 pr-3">{{ $location['review_link_present'] ? __('Yes') : __('No') }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_status'] }}</td>
                                <td class="py-2 pr-3">{{ $location['open_seo_suggestions'] }} <span class="text-xs text-gray-500">{{ __('Advisory') }}</span></td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="8">{{ __('Waiting for first Business Profile sync.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-100" data-data-source-legend>
            <h2 class="font-semibold">{{ __('Data-source legend') }}</h2>
            <div class="mt-2 grid gap-2 md:grid-cols-2">
                <p>{{ __('Business Profile snapshot = official profile-level rating/count from sync.') }}</p>
                <p>{{ __('Synced reviews = recent imported review rows.') }}</p>
                <p>{{ __('Waiting for sync = data is still being imported.') }}</p>
                <p>{{ __('Advisory = review before publishing. Greplio does not post to Google automatically.') }}</p>
                <p>{{ __('Draft = requires human review. AI replies are drafts requiring human review.') }}</p>
                <p>{{ __('SEO suggestions only. Confirm accuracy before publishing.') }}</p>
            </div>
        </section>
    </div>
</x-filament-panels::page>
