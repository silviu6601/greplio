<x-filament-panels::page>
    @php $summary = $this->summary(); @endphp
    <div class="space-y-6">
        <div class="rounded-lg border border-gray-950/10 bg-white px-4 py-3 text-sm text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
            {{ __('Greplio detects review-growth opportunities and recurring customer issues from real review evidence. Everything here is factual; no review requests are sent and no external action is executed without your approval.') }}
        </div>

        @if (($summary['empty'] ?? true) === true)
            <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('No growth signals or issues found yet.') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Greplio keeps monitoring reviews and will surface the first finding here.') }}</p>
            </div>
        @else
            <div class="grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Tracked locations') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ count($summary['review_growth']['locations']) }}</p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Recurring issues') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $summary['proof']['issues_open'] }}</p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Prepared actions') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $summary['proof']['actions_prepared'] }}</p>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Greplio found') }}</h2>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @if (($summary['review_growth']['priority'] ?? null) !== null)
                        @php $p = $summary['review_growth']['priority']; @endphp
                        <div class="px-4 py-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Review growth opportunity') }} · {{ $p['location_name'] }}</p>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">
                                {{ $p['signals']['reviews_last_30d'] }} {{ __('reviews in the last 30 days') }} · {{ $p['signals']['reviews_last_7d'] }} {{ __('in the last 7 days') }} · {{ $p['signals']['days_since_latest_review'] !== null ? __('last review :days days ago', ['days' => $p['signals']['days_since_latest_review']]) : __('no reviews yet') }}
                            </p>
                            <p class="mt-0.5 text-xs text-gray-400">{{ $p['state'] }}</p>
                        </div>
                    @endif
                    @forelse ($summary['active_issues'] as $issue)
                        <div class="px-4 py-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $issue['title'] }} · {{ $issue['location_name'] }}</p>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $issue['summary'] }}</p>
                            <p class="mt-0.5 text-xs text-gray-400">
                                {{ __('Trend') }}: {{ $issue['trend'] }} · {{ __('Status') }}: {{ str_replace('_', ' ', $issue['status']) }} · {{ __('Severity') }}: {{ $issue['severity'] }}
                            </p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No recurring customer issues are being tracked.') }}</div>
                    @endforelse
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Greplio prepared') }}</h2>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse ($summary['campaigns'] as $campaign)
                        <div class="px-4 py-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Review request campaign') }} ({{ $campaign['status'] }})</p>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $campaign['message_body'] }}</p>
                            <p class="mt-0.5 text-xs text-gray-400">{{ __('Nothing was sent; this draft awaits your approval.') }}</p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No prepared review request campaigns yet.') }}</div>
                    @endforelse
                    @forelse ($summary['actions'] as $action)
                        <div class="px-4 py-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $action['title'] }}</p>
                            <p class="mt-0.5 text-xs text-gray-400">{{ __('Staff task') }} · {{ $action['status'] }}@if ($action['completed_at'] !== null) · {{ __('completed :at', ['at' => \Illuminate\Support\Carbon::parse($action['completed_at'])->toDateString()]) }}@endif</p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No prepared operational actions yet.') }}</div>
                    @endforelse
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Outcomes') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Observed changes are like-for-like and never claimed as caused by Greplio.') }}</p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse (collect($summary['issues'])->where('action_status', 'completed')->values() as $issue)
                        <div class="px-4 py-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $issue['title'] }} · {{ $issue['location_name'] }}</p>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">
                                {{ __('After the action, :theme mentions were :current in the latest 30-day window (baseline :baseline).', ['theme' => $issue['issue_type'], 'current' => $issue['current_value'] ?? $issue['current_period_count'], 'baseline' => $issue['baseline_value'] ?? $issue['previous_period_count']]) }}
                            </p>
                            <p class="mt-0.5 text-xs text-gray-400">{{ __('Outcome') }}: {{ str_replace('_', ' ', $issue['outcome_state']) }}</p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No completed actions with outcome windows yet.') }}</div>
                    @endforelse
                </div>
            </div>

            @if (($summary['proof']['dashboard_line'] ?? null) !== null)
                <div class="rounded-lg bg-gray-50 px-4 py-2.5 ring-1 ring-gray-100 dark:bg-white/5 dark:ring-white/10">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $summary['proof']['dashboard_line'] }}</p>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
