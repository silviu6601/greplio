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
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Review growth operating loop') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Audience, campaign approval, delivery/click evidence, and observed review activity. Nothing is sent without your approval.') }}</p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    <div class="px-4 py-3">
                        <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Eligible audience') }}</p>
                        <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">
                            {{ __(':email by email · :sms by SMS · :total total contacts', [
                                'email' => $summary['audience_totals']['eligible_email'] ?? 0,
                                'sms' => $summary['audience_totals']['eligible_sms'] ?? 0,
                                'total' => $summary['audience_totals']['total'] ?? 0,
                            ]) }}
                        </p>
                        <p class="mt-0.5 text-xs text-gray-400">
                            {{ __(':suppressed suppressed · :cooldown in cooldown · :invalid invalid', [
                                'suppressed' => $summary['audience_totals']['suppressed'] ?? 0,
                                'cooldown' => $summary['audience_totals']['cooldown_excluded'] ?? 0,
                                'invalid' => $summary['audience_totals']['invalid_contact'] ?? 0,
                            ]) }}
                        </p>
                        @if (count($summary['audience'] ?? []) > 0)
                            <div class="mt-3 overflow-x-auto">
                                <table class="w-full text-left text-xs text-gray-600 dark:text-gray-300">
                                    <thead class="text-gray-400">
                                        <tr>
                                            <th class="py-1 pr-3 font-medium">{{ __('Location') }}</th>
                                            <th class="py-1 pr-3 font-medium">{{ __('Contacts') }}</th>
                                            <th class="py-1 pr-3 font-medium">{{ __('Eligible email') }}</th>
                                            <th class="py-1 pr-3 font-medium">{{ __('Eligible SMS') }}</th>
                                            <th class="py-1 pr-3 font-medium">{{ __('Suppressed') }}</th>
                                            <th class="py-1 font-medium">{{ __('Cooldown') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($summary['audience'] as $audienceRow)
                                            <tr class="border-t border-gray-950/5 dark:border-white/5">
                                                <td class="py-1.5 pr-3">{{ $audienceRow['location_name'] }}</td>
                                                <td class="py-1.5 pr-3">{{ $audienceRow['counts']['total'] }}</td>
                                                <td class="py-1.5 pr-3">{{ $audienceRow['counts']['eligible_email'] }}</td>
                                                <td class="py-1.5 pr-3">{{ $audienceRow['counts']['eligible_sms'] }}</td>
                                                <td class="py-1.5 pr-3">{{ $audienceRow['counts']['suppressed'] }}</td>
                                                <td class="py-1.5">{{ $audienceRow['counts']['cooldown_excluded'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                    @forelse ($summary['campaign_detail'] as $campaign)
                        <div class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Campaign') }}: {{ $campaign['location_name'] ?? '' }} ({{ $campaign['channel'] }})</p>
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $campaign['status']) }}</span>
                                @if ($campaign['awaiting_approval'])
                                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-700 dark:bg-amber-500/20 dark:text-amber-300">{{ __('Awaiting approval') }}</span>
                                @elseif ($campaign['approved_at'] !== null)
                                    <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">{{ __('Approved :at', ['at' => \Illuminate\Support\Carbon::parse($campaign['approved_at'])->toDateString()]) }}</span>
                                @endif
                            </div>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $campaign['message_body'] }}</p>
                            <p class="mt-0.5 text-xs text-gray-400">
                                {{ __(':eligible eligible · :sent sent · :accepted provider accepted · :delivered delivered · :clicks clicked · :observed reviews observed after campaign', [
                                    'eligible' => $campaign['eligible_recipients_count'],
                                    'sent' => $campaign['sent_count'],
                                    'accepted' => $campaign['funnel']['provider_accepted'] ?? 0,
                                    'delivered' => $campaign['funnel']['delivered'] ?? 0,
                                    'clicks' => $campaign['clicks'],
                                    'observed' => $campaign['funnel']['reviews_observed_after_campaign'] ?? 0,
                                ]) }}
                                <span class="text-gray-400">· {{ __('attribution: temporal association only') }}</span>
                            </p>
                            @if (($campaign['outcome']['wording'] ?? null) !== null)
                                <p class="mt-0.5 text-xs text-gray-400">{{ $campaign['outcome']['wording'] }}</p>
                            @endif
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No prepared review request campaigns yet.') }}</div>
                    @endforelse
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Customer data sources') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Continuous customer/visit ingestion feeds the audience above. Connect a source or map locations when Greplio has no way to reach customers for review requests.') }}</p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse ($summary['customer_data']['source_health'] ?? [] as $sourceRow)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                            <div>
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $sourceRow['location_name'] }}</p>
                                <p class="text-xs text-gray-400">
                                    {{ __(':events events received · last ingestion :last', [
                                        'events' => $sourceRow['events_received'] ?? 0,
                                        'last' => $sourceRow['last_ingestion_at'] !== null
                                            ? \Illuminate\Support\Carbon::parse($sourceRow['last_ingestion_at'])->diffForHumans()
                                            : __('never'),
                                    ]) }}
                                </p>
                            </div>
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', (string) ($sourceRow['state'] ?? 'not_configured')) }}</span>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No customer data sources configured.') }}</div>
                    @endforelse
                </div>
                @if (count($summary['customer_data']['sources'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('Connections') }}</p>
                        @foreach ($summary['customer_data']['sources'] as $connectionRow)
                            <div class="mt-1 flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span class="text-gray-900 dark:text-white">{{ $connectionRow['name'] }} <span class="text-xs text-gray-400">({{ $connectionRow['source_type'] }})</span></span>
                                <span class="text-xs text-gray-400">
                                    {{ __(':accepted accepted · :invalid invalid · :unresolved unresolved · :created recipients', [
                                        'accepted' => $connectionRow['events_accepted'],
                                        'invalid' => $connectionRow['events_invalid'],
                                        'unresolved' => $connectionRow['events_unresolved'],
                                        'created' => $connectionRow['recipients_created'],
                                    ]) }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Operational actions') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                        {{ __(':needs need attention · :overdue overdue · completion is never treated as issue resolution.', [
                            'needs' => count($summary['operations']['needs_you'] ?? []),
                            'overdue' => $summary['operations']['health']['overdue'] ?? 0,
                        ]) }}
                    </p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse (($summary['operations']['actions'] ?? []) as $action)
                        <div class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $action['title'] }}</p>
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $action['status']) }}</span>
                                @if ($action['overdue'])
                                    <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs text-red-700 dark:bg-red-500/20 dark:text-red-300">{{ __('Overdue') }}</span>
                                @endif
                                @if ($action['needs_owner'])
                                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-700 dark:bg-amber-500/20 dark:text-amber-300">{{ __('Needs owner') }}</span>
                                @endif
                            </div>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $action['description'] }}</p>
                            <p class="mt-0.5 text-xs text-gray-400">
                                {{ __('Location') }}: {{ $action['location_name'] ?? '-' }} ·
                                {{ __('Owner') }}: {{ $action['assigned_name'] ?? __('unassigned') }} ·
                                {{ __('Due') }}: {{ $action['due_at'] !== null ? \Illuminate\Support\Carbon::parse($action['due_at'])->format('M j') : '-' }}
                                @if ($action['completion_criterion'] !== null)
                                    · {{ __('Complete when') }}: {{ $action['completion_criterion'] }}
                                @endif
                            </p>
                            @if ($action['evidence'] !== null && count($action['evidence']) > 0)
                                <p class="mt-0.5 text-xs text-gray-400">
                                    {{ __('Evidence') }}: {{ $action['evidence']['current_period_count'] ?? 0 }} current / {{ $action['evidence']['previous_period_count'] ?? 0 }} previous mentions
                                </p>
                            @endif
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No operational actions prepared yet.') }}</div>
                    @endforelse
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Monitoring outcomes') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Issues wait for comparable post-action review evidence before any outcome label.') }}</p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse (($summary['operations']['monitoring_outcomes'] ?? []) as $outcome)
                        <div class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ str_replace('_', ' ', $outcome['issue_type']) }} · {{ $outcome['location_name'] }}</p>
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $outcome['outcome_state']) }}</span>
                            </div>
                            <p class="mt-0.5 text-xs text-gray-400">
                                {{ __('Baseline') }}: {{ $outcome['baseline_value'] }} ·
                                {{ __('So far') }}: {{ $outcome['early_signal'] ?? $outcome['current_value'] }} mentions
                            </p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No issues in monitoring yet.') }}</div>
                    @endforelse
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Resolved / history') }}</h2>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse (($summary['operations']['resolved_history'] ?? []) as $history)
                        <div class="px-4 py-3 text-sm">
                            <p class="text-gray-900 dark:text-white">
                                {{ str_replace('_', ' ', $history['issue_type']) }} · {{ $history['location_name'] }}
                                @if ($history['reopened'])
                                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-700 dark:bg-amber-500/20 dark:text-amber-300">{{ __('Reopened') }}</span>
                                @endif
                            </p>
                            <p class="mt-0.5 text-xs text-gray-400">
                                {{ __('Resolved') }}: {{ $history['resolved_at'] !== null ? \Illuminate\Support\Carbon::parse($history['resolved_at'])->format('M j, Y') : '-' }}
                                @if ($history['previous_resolved_at'] !== null)
                                    · {{ __('Previously resolved') }}: {{ \Illuminate\Support\Carbon::parse($history['previous_resolved_at'])->format('M j, Y') }}
                                @endif
                            </p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No resolved issue history yet.') }}</div>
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
                            <p class="mt-0.5 text-xs text-gray-400">
                                @if ((int) $campaign['sent_count'] > 0)
                                    {{ __(':count request(s) sent; outcomes are observed without claiming causation.', ['count' => $campaign['sent_count']]) }}
                                @else
                                    {{ __('Nothing was sent; this draft awaits your approval.') }}
                                @endif
                            </p>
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

            @php($history = $this->outcomeHistory())
            @if (($history['issues'] ?? []) !== [] || ($history['actions'] ?? []) !== [])
                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Outcome history') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Longitudinal facts only — association, never causation.') }}</p>
                    </div>
                    <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                        @foreach (array_slice($history['actions'] ?? [], 0, 5) as $action)
                            <div class="px-4 py-3">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $action['location_name'] }} · {{ str_replace('_', ' ', $action['action_type']) }}</p>
                                <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">
                                    {{ __('Completed :completed. Baseline window :baseline signal, post window :post signal.', [
                                        'completed' => $action['completed_at'],
                                        'baseline' => $action['baseline_signal'],
                                        'post' => $action['post_signal'],
                                    ]) }}
                                </p>
                                <p class="mt-0.5 text-xs text-gray-400">
                                    {{ __('Outcome') }}: {{ str_replace('_', ' ', $action['outcome_state']) }} ·
                                    {{ __('Association') }}: {{ str_replace('_', ' ', $action['association_strength']) }} ·
                                    {{ __('Causality') }}: {{ $action['causality'] }}
                                </p>
                            </div>
                        @endforeach
                        @foreach (array_slice($history['issues'] ?? [], 0, 5) as $issue)
                            <div class="px-4 py-3">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $issue['location_name'] }} · {{ str_replace('_', ' ', $issue['issue_type']) }}</p>
                                <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">
                                    {{ __('Status') }}: {{ str_replace('_', ' ', $issue['status']) }} ·
                                    {{ __('Stability') }}: {{ str_replace('_', ' ', $issue['stability_class']) }}
                                    @if ($issue['days_without_recurrence'] !== null)
                                        · {{ __('No recurrence for') }} {{ $issue['days_without_recurrence'] }} {{ __('days') }}
                                    @endif
                                </p>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
