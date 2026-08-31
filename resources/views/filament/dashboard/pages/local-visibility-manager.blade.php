@php
    $decisions = collect($manager['decisions'] ?? [])
        ->filter(fn (array $row): bool => ($row['state'] ?? '') !== \App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA)
        ->values();
@endphp

@if ($decisions->isNotEmpty())
    <div class="space-y-4">
        @foreach ($decisions as $decision)
            <div class="overflow-hidden rounded-xl border border-teal-950/10 bg-white dark:border-white/10 dark:bg-white/5" data-local-visibility-manager>
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-950/10 bg-teal-50/60 px-4 py-3 dark:border-white/10 dark:bg-teal-500/5">
                    <div>
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">
                            {{ __('Local Visibility Manager') }} · {{ $decision['location_name'] }}
                        </h2>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                            {{ $decision['priority_reason'] }}
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-300">
                            {{ ucfirst($decision['state']) }}
                        </span>
                        @if ($decision['observation_freshness'] === \App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService::FRESHNESS_STALE)
                            <span class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">
                                {{ __('Measurements need refreshing') }}
                            </span>
                        @endif
                    </div>
                </div>

                <div class="space-y-4 px-4 py-4">
                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('What I found') }}</h3>
                        @if (($decision['ai']['summary'] ?? null) !== null)
                            <p class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $decision['ai']['summary'] }}</p>
                        @endif
                        <ul class="mt-2 space-y-1.5">
                            @foreach ($decision['findings'] as $finding)
                                <li class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-teal-500"></span>
                                    {{ $finding }}
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Why it matters') }}</h3>
                        <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $decision['ai']['why_it_matters'] ?? $decision['why_it_matters'] }}</p>
                    </div>

                    @if (count($decision['relevant_competitors']) > 0)
                        <div>
                            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Competitors to watch') }}</h3>
                            <div class="mt-2 overflow-hidden rounded-lg border border-gray-950/10 dark:border-white/10">
                                <table class="w-full text-left text-sm">
                                    <thead class="border-b border-gray-950/10 bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                                        <tr>
                                            <th class="px-3 py-2 font-medium">{{ __('Business') }}</th>
                                            <th class="px-3 py-2 font-medium">{{ __('Market position') }}</th>
                                            <th class="px-3 py-2 font-medium">{{ __('Recurrence') }}</th>
                                            <th class="px-3 py-2 font-medium">{{ __('Rating') }}</th>
                                            <th class="px-3 py-2 font-medium">{{ __('Reviews') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-950/5 dark:divide-white/5">
                                        @foreach ($decision['relevant_competitors'] as $competitor)
                                            <tr>
                                                <td class="px-3 py-2 font-medium text-gray-900 dark:text-white">{{ $competitor['business_name'] }}</td>
                                                <td class="px-3 py-2 text-gray-700 dark:text-gray-300">#{{ $competitor['market_observed_position'] }}</td>
                                                <td class="px-3 py-2 text-gray-700 dark:text-gray-300">
                                                    {{ $competitor['current_tracked_term_recurrence'] }} {{ __('tracked search(s)') }}
                                                </td>
                                                <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $competitor['rating'] !== null ? number_format($competitor['rating'], 1) : '—' }}</td>
                                                <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $competitor['review_count'] ?? '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('What I recommend') }}</h3>
                        <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $decision['ai']['recommendation'] ?? $decision['recommendation_text'] }}</p>
                        @if (($decision['ai']['caveat'] ?? null) !== null)
                            <p class="mt-1 text-xs text-gray-400">{{ $decision['ai']['caveat'] }}</p>
                        @endif
                        @if ($decision['can_greplio_prepare_action'])
                            <p class="mt-1 text-xs text-gray-400">{{ __('Greplio can prepare this in a later step — nothing is executed automatically.') }}</p>
                        @endif
                        @if ($decision['needs_human'])
                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ __('This needs your review before any change is made.') }}</p>
                        @endif
                    </div>

                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('What happens next') }}</h3>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $decision['ai']['greplio_next_step'] ?? $decision['what_happens_next'] }}</p>
                        @if (($decision['action']['action_reason'] ?? null) !== null)
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $decision['action']['action_reason'] }}</p>
                        @endif
                        @if (($decision['action']['human_reason'] ?? null) !== null)
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $decision['action']['human_reason'] }}</p>
                        @endif
                        @if (($decision['action']['action_state'] ?? null) !== null)
                            <p class="mt-1 text-xs text-gray-400">{{ __('Action state') }}: {{ str_replace('_', ' ', $decision['action']['action_state']) }}</p>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif
