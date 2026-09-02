<x-filament-panels::page>
    @php $hq = $this->intelligence('30d'); @endphp
    <div class="space-y-6">
        <div class="rounded-lg border border-gray-950/10 bg-white px-4 py-3 text-sm text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
            {{ __('HQ Intelligence aggregates the existing specialized managers. Every number is factual; no scores, no invented outcomes, and nothing is ever attributed to Greplio without real evidence.') }}
        </div>

        @if (($hq['total_locations'] ?? 0) === 0)
            <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('No locations available.') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('HQ Intelligence appears once locations are connected and monitored.') }}</p>
            </div>
        @else
            <div class="rounded-xl border border-teal-950/10 bg-teal-50/60 px-4 py-3 dark:border-white/10 dark:bg-teal-500/5">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Portfolio status') }}</h2>
                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $hq['executive_summary'] }}</p>
                @if (($hq['canonical_nba'] ?? null) !== null)
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Greplio\'s priority') }}: {{ $hq['canonical_nba']['title'] }} · {{ $hq['canonical_nba']['target_location_name'] ?? '' }}
                    </p>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('HQ priorities') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Bounded cross-location operational list (max 5).') }}</p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse ($hq['priority_locations'] as $priority)
                        <div class="px-4 py-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $priority['location_name'] }}</p>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $priority['primary_reason'] }}</p>
                            <p class="mt-0.5 text-xs text-gray-400">{{ $priority['why_now'] }}</p>
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No location currently needs HQ attention.') }}</div>
                    @endforelse
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Location performance') }}</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-gray-950/10 bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Location') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Rating') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Reviews 30d') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Growth') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Issues') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Actions') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Google') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-950/5 dark:divide-white/5">
                            @foreach ($hq['locations'] as $row)
                                <tr>
                                    <td class="px-4 py-3 font-medium text-gray-900 dark:text-white">{{ $row['location_name'] }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $row['rating'] !== null ? number_format($row['rating'], 1) : '—' }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $row['reviews_last_30d'] }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ str_replace('_', ' ', $row['review_growth_state']) }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $row['open_issues'] }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $row['prepared_actions'] }}/{{ $row['completed_actions'] }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $row['google_connection'] }}</td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium {{ $row['attention_state'] === 'healthy' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300' }}">
                                            {{ str_replace('_', ' ', $row['attention_state']) }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Organization-wide issues') }}</h2>
                    </div>
                    <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                        @forelse ($hq['organization_issues'] as $issue)
                            <div class="px-4 py-3">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $issue['issue_type'] }} · {{ $issue['locations_affected'] }} {{ __('location(s)') }}</p>
                                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('Current') }}: {{ $issue['current_evidence_count'] }} · {{ __('Previous') }}: {{ $issue['previous_comparable_count'] }} · {{ __('Trend') }}: {{ $issue['trend'] }}
                                </p>
                            </div>
                        @empty
                            <div class="px-4 py-3 text-sm text-gray-400">{{ __('No theme recurs across multiple locations yet.') }}</div>
                        @endforelse
                    </div>
                </div>

                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Peer benchmarks') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Portfolio median comparisons for comparable metrics only.') }}</p>
                    </div>
                    <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                        <div class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                            {{ __('Review velocity median') }}: {{ $hq['peer_benchmarks']['review_velocity_median'] ?? '—' }}
                        </div>
                        <div class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                            {{ __('Open issues median') }}: {{ $hq['peer_benchmarks']['open_issues_median'] ?? '—' }}
                        </div>
                        <div class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                            {{ __('Rating median') }}: {{ $hq['peer_benchmarks']['rating_median'] !== null ? number_format($hq['peer_benchmarks']['rating_median'], 1) : '—' }}
                        </div>
                    </div>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Review growth') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Campaigns, eligible audience, and observed activity — never fake conversion.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Campaigns awaiting approval') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['review_growth']['campaigns_awaiting_approval'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Eligible recipients') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['review_growth']['eligible_review_request_recipients'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Requests sent (30d)') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['review_growth']['requests_sent_30d'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Link clicks (30d)') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['review_growth']['link_clicks_30d'] ?? 0 }}</p>
                    </div>
                </div>
                @if (count($hq['review_growth']['locations_with_low_review_velocity'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        {{ __('Locations needing review-growth attention') }}: {{ implode(', ', $hq['review_growth']['locations_with_low_review_velocity']) }}
                    </div>
                @endif
                @if (count($hq['review_growth']['locations_without_source'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        {{ __('Locations with no customer data source connected') }}: {{ implode(', ', $hq['review_growth']['locations_without_source']) }}
                    </div>
                @endif
                @if (count($hq['review_growth']['locations_with_enough_audience'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        {{ __('Locations with enough eligible audience for review growth') }}: {{ implode(', ', $hq['review_growth']['locations_with_enough_audience']) }}
                    </div>
                @endif
                @if (count($hq['review_growth']['locations_actively_sending'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        {{ __('Locations actively sending review requests') }}: {{ implode(', ', $hq['review_growth']['locations_actively_sending']) }}
                    </div>
                @endif
                @if (($hq['review_growth']['post_campaign_review_activity']['campaigns_with_observation'] ?? 0) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        {{ __(':count campaign(s) show observed review activity afterward (:reviews reviews observed; temporal association only, no causation claimed).', [
                            'count' => $hq['review_growth']['post_campaign_review_activity']['campaigns_with_observation'],
                            'reviews' => $hq['review_growth']['post_campaign_review_activity']['reviews_observed_after_campaign'],
                        ]) }}
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Proof of value') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Factual lifecycle counts; prepared, executed, verified and outcome remain distinct.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Issues detected') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['issues_detected'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Actions prepared/completed') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['actions_prepared'] }}/{{ $hq['proof']['actions_completed'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Posts published/verified') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['posts_published_verified'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Replies published') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['replies_published'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Campaigns prepared/approved') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['campaigns_prepared'] }}/{{ $hq['proof']['campaigns_approved'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Requests sent') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['requests_sent'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Link clicks') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['request_link_clicks'] }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Reviews observed after campaigns') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['proof']['reviews_observed_after_campaign'] }}</p>
                    </div>
                </div>

                @if (count($hq['proof_timeline']) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Recent activity') }}</h3>
                        <ul class="mt-2 space-y-1.5">
                            @foreach (array_slice($hq['proof_timeline'], 0, 8) as $event)
                                <li class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-teal-500"></span>
                                    <span>{{ $event['title'] }}@if ($event['location']) · {{ $event['location'] }}@endif · {{ \Illuminate\Support\Carbon::parse($event['event_date'])->diffForHumans() }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Autonomy & trust') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Factual automation history — no autonomy score.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations in autopilot') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ count($hq['autonomy']['locations_in_autopilot'] ?? []) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations paused') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ count($hq['autonomy']['locations_paused'] ?? []) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Auto actions (30d)') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['autonomy']['auto_actions_30d'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Actions awaiting approval') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['autonomy']['actions_requiring_approval'] ?? 0 }}</p>
                    </div>
                </div>
                @if (count($hq['autonomy']['exceptions'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('Exceptions worth attention') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach ($hq['autonomy']['exceptions'] as $exception)
                                <li>{{ $exception }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Operations') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Factual operations health — no operations score.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Actions needing attention') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ ($hq['operations']['health']['needs_assignment'] ?? 0) + ($hq['operations']['health']['overdue'] ?? 0) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Overdue') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['operations']['health']['overdue'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Monitoring outcomes') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['operations']['health']['monitoring_outcome'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Active initiatives') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ count($hq['operations']['initiatives'] ?? []) }}</p>
                    </div>
                </div>
                @if (count($hq['operations']['exceptions'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('Operations exceptions') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach ($hq['operations']['exceptions'] as $exception)
                                <li>{{ $exception }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Operating cycle') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Greplio coordinates specialist managers continuously.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Last cycle') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['operating_cycle']['last_successful_cycle'] !== null ? \Illuminate\Support\Carbon::parse($hq['operating_cycle']['last_successful_cycle'])->diffForHumans() : '—' }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations processed') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['operating_cycle']['locations_processed'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Greplio handled') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['operating_cycle']['automatic_actions'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Needs you') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['operating_cycle']['human_exceptions'] ?? 0 }}</p>
                    </div>
                </div>
                @if (count($hq['needs_you']['secondary'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('Also needs you') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach (array_slice($hq['needs_you']['secondary'] ?? [], 0, 5) as $item)
                                <li>{{ $item['title'] }}@if ($item['detail']) · {{ $item['detail'] }}@endif</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Reputation across sources') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Factual source metrics — never a blended overall rating.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Sources connected') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['multi_source']['sources_connected'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations with source gaps') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ count($hq['multi_source']['locations_with_source_gaps'] ?? []) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Multi-source issues') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ count($hq['multi_source']['multi_source_issues'] ?? []) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('New reviews (7d)') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ array_sum($hq['multi_source']['new_reviews_by_source'] ?? []) }}</p>
                    </div>
                </div>
                @if (count($hq['multi_source']['source_divergence'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        {{ __('Reputation differs materially across sources at') }} {{ count($hq['multi_source']['source_divergence']) }} location(s).
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Competitive growth') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Factual market opportunities — no competitive score, no ranking-causation claims.') }}</p>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Actionable markets') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['competitive_growth']['actionable_markets'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations tracked') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['competitive_growth']['locations_tracked'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Tracked queries') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['competitive_growth']['tracked_query_count'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Competitors observed') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hq['competitive_growth']['competitors_observed'] ?? 0 }}</p>
                    </div>
                </div>
                @if (count($hq['competitive_growth']['top_opportunities'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('Top market opportunities') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach (array_slice($hq['competitive_growth']['top_opportunities'] ?? [], 0, 5) as $opportunity)
                                <li>{{ $opportunity['location_name'] }} — {{ $opportunity['query'] }} ({{ str_replace('_', ' ', $opportunity['gap_type']) }})
                                    @if ($opportunity['already_handled']) · {{ __('Greplio already handling') }}@endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Outcomes & learning') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Last 90 days of your own history, like-for-like 30-day observation windows — association, never causation. No outcome score.') }}</p>
                </div>
                @php($outcomes = $hq['outcomes_and_learning'] ?? [])
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Resolved & stable') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $outcomes['period_summary']['issues_resolved_stable'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Reopened issues') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $outcomes['period_summary']['issues_reopened'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Actions with outcome data') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $outcomes['period_summary']['actions_with_outcome_data'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Data maturity') }}</p>
                        <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ str_replace('_', ' ', $outcomes['data_maturity'] ?? 'early') }}</p>
                    </div>
                </div>
                @if (count($outcomes['management_patterns'] ?? []) > 0)
                    <div class="border-t border-gray-950/10 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('What Greplio is learning') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach (array_slice($outcomes['management_patterns'], 0, 3) as $pattern)
                                <li>{{ str_replace('_', ' ', $pattern['pattern_type']) }} — {{ $pattern['facts'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
