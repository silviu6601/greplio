{{--
    Step 43 — the Executive Business Review detail.

    Every value comes from the stored facts snapshot produced by
    GreplioExecutiveBusinessReviewService. Nothing is recomputed on render: no
    AI call, no provider call, no metric invented in the view.
--}}
@php
    $review = $this->executiveReport();
    $meta = $review['meta'] ?? [];
    $period = $review['period'] ?? [];
    $portfolio = $review['portfolio_snapshot'] ?? [];
    $handled = $review['greplio_handled'] ?? [];
@endphp

<div class="space-y-5">
    {{-- HEADER --}}
    <div>
        <div class="flex flex-wrap items-center gap-2">
            <x-filament::badge color="primary">{{ $meta['type_label'] ?? __('Business review') }}</x-filament::badge>
            <x-filament::badge color="gray">{{ $meta['origin_label'] ?? __('Automatic') }}</x-filament::badge>
            <x-filament::badge color="success">{{ __('Canonical period') }}</x-filament::badge>
            @if (($meta['window_label'] ?? null) !== null)
                <x-filament::badge color="info">{{ $meta['window_label'] }}</x-filament::badge>
            @endif
        </div>
        <h2 class="mt-2 text-lg font-semibold text-gray-950 dark:text-white">
            {{ $period['label'] ?? '' }}
        </h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ $period['start'] ?? '' }} – {{ $period['end'] ?? '' }} · {{ $meta['scope_label'] ?? __('All locations') }}
            @if (($meta['generated_at'] ?? null) !== null)
                · {{ __('Generated') }} {{ \Illuminate\Support\Carbon::parse($meta['generated_at'])->format('M j, Y') }}
            @endif
        </p>
    </div>

    {{-- EXECUTIVE SUMMARY --}}
    <x-filament::section :heading="__('Executive summary')" compact>
        <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-200">
            @foreach (($review['executive_summary'] ?? []) as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    </x-filament::section>

    {{-- PORTFOLIO SNAPSHOT (current canonical facts) --}}
    <x-filament::section :heading="__('Portfolio snapshot')" compact>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            @foreach ([
                ['label' => __('Average rating'), 'value' => $portfolio['average_rating'] !== null ? number_format((float) $portfolio['average_rating'], 2) : null],
                ['label' => __('Total reviews'), 'value' => $portfolio['total_reviews'] !== null ? number_format((int) $portfolio['total_reviews']) : null],
                ['label' => __('New reviews this period'), 'value' => $portfolio['new_reviews_period'] !== null ? (string) $portfolio['new_reviews_period'] : null],
                ['label' => __('Locations monitored'), 'value' => ($portfolio['locations_monitored'] ?? null) !== null ? (string) $portfolio['locations_monitored'] : null],
                ['label' => __('Open customer issues'), 'value' => $portfolio['open_customer_issues'] !== null ? (string) $portfolio['open_customer_issues'] : null],
                ['label' => __('Profile issues'), 'value' => isset($portfolio['profile_issues']) ? (string) $portfolio['profile_issues'] : null],
                ['label' => __('Needs your attention'), 'value' => isset($portfolio['needs_you']) ? (string) $portfolio['needs_you'] : null],
                ['label' => __('Ready for you'), 'value' => isset($portfolio['ready_for_you']) ? (string) $portfolio['ready_for_you'] : null],
            ] as $cell)
                @if ($cell['value'] !== null)
                    <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                        <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $cell['label'] }}</p>
                        <p class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $cell['value'] }}</p>
                    </div>
                @endif
            @endforeach
        </div>
    </x-filament::section>

    {{-- WHAT CHANGED --}}
    @if (($review['what_changed'] ?? []) !== [])
        <x-filament::section :heading="__('What changed')" compact>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left text-gray-700 dark:text-gray-200">
                    <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-1.5 pr-3">{{ __('What changed') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Location') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Current') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Previous') }}</th>
                            <th class="py-1.5">{{ __('Source') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($review['what_changed'] as $row)
                            <tr class="border-t border-gray-100 dark:border-white/10">
                                <td class="py-1.5 pr-3">{{ $row['what_changed'] }}</td>
                                <td class="py-1.5 pr-3">{{ $row['location'] }}</td>
                                <td class="py-1.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $row['current_state'] }}</td>
                                <td class="py-1.5 pr-3">{{ $row['previous_state'] ?? __('No prior value') }}</td>
                                <td class="py-1.5 text-gray-500 dark:text-gray-400">{{ $row['source'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    {{-- WHAT GREPLIO HANDLED --}}
    @if (($handled['categories'] ?? []) !== [])
        <x-filament::section :heading="__('What Greplio handled')" compact>
            <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($handled['categories'] as $row)
                    <li class="flex items-baseline justify-between gap-3">
                        <span>{{ $row['example'] ?? $row['activity_type'] }}</span>
                        <span class="font-medium text-gray-950 dark:text-white">{{ $row['count'] }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ trans_choice(':count background management action recorded|:count background management actions recorded', (int) ($handled['total'] ?? 0), ['count' => (int) ($handled['total'] ?? 0)]) }}
            </p>
        </x-filament::section>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        {{-- NEEDS YOUR ATTENTION --}}
        @if (($review['needs_you'] ?? []) !== [])
            <x-filament::section :heading="__('Needs your attention')" compact>
                <ul class="space-y-3 text-sm text-gray-700 dark:text-gray-200">
                    @foreach ($review['needs_you'] as $item)
                        <li>
                            <p class="font-medium text-gray-950 dark:text-white">{{ $item['location'] }} — {{ $item['what'] }}</p>
                            <p class="text-gray-600 dark:text-gray-300">{{ $item['why'] }}</p>
                            @if (($item['action_url'] ?? null) !== null)
                                <a href="{{ $item['action_url'] }}" class="mt-1 inline-block font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $item['action_label'] }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        {{-- READY FOR YOU --}}
        @if (($review['ready_for_you'] ?? []) !== [])
            <x-filament::section :heading="__('Ready for you')" compact>
                <ul class="space-y-3 text-sm text-gray-700 dark:text-gray-200">
                    @foreach ($review['ready_for_you'] as $item)
                        <li>
                            <p class="font-medium text-gray-950 dark:text-white">{{ $item['location'] }} — {{ $item['what'] }}</p>
                            <p class="text-gray-600 dark:text-gray-300">{{ $item['why'] }}</p>
                            @if (($item['action_url'] ?? null) !== null)
                                <a href="{{ $item['action_url'] }}" class="mt-1 inline-block font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $item['action_label'] }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif
    </div>

    {{-- WATCHING --}}
    @if (($review['watching'] ?? []) !== [])
        <x-filament::section :heading="__('Watching')" compact>
            <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($review['watching'] as $item)
                    <li>{{ $item['location'] }} — {{ $item['what'] }}<span class="text-gray-500 dark:text-gray-400"> · {{ $item['why'] }}</span></li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    {{-- LOCATION COMPARISON --}}
    @if (($review['location_comparison'] ?? []) !== [])
        <x-filament::section :heading="__('Location comparison')" compact>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left text-gray-700 dark:text-gray-200">
                    <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-1.5 pr-3">{{ __('Location') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Rating') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Reviews') }}</th>
                            <th class="py-1.5 pr-3">{{ __('New reviews') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Customer issues') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Profile issues') }}</th>
                            <th class="py-1.5 pr-3">{{ __('Needs you') }}</th>
                            <th class="py-1.5">{{ __('Ready') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($review['location_comparison'] as $row)
                            <tr class="border-t border-gray-100 dark:border-white/10">
                                <td class="py-1.5 pr-3">{{ $row['location_name'] }}</td>
                                <td class="py-1.5 pr-3">{{ $row['rating'] !== null ? number_format((float) $row['rating'], 2) : '—' }}</td>
                                <td class="py-1.5 pr-3">{{ $row['total_reviews'] !== null ? number_format((int) $row['total_reviews']) : '—' }}</td>
                                <td class="py-1.5 pr-3">{{ $row['new_reviews_period'] }}</td>
                                <td class="py-1.5 pr-3">{{ $row['open_customer_issues'] }}</td>
                                <td class="py-1.5 pr-3">{{ $row['profile_issues'] }}</td>
                                <td class="py-1.5 pr-3">{{ $row['needs_attention_count'] }}</td>
                                <td class="py-1.5">{{ $row['ready_count'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Informational comparison only — no ranking or score is implied.') }}</p>
        </x-filament::section>
    @endif

    {{-- FOCUS NEXT --}}
    @if (($review['focus_next'] ?? []) !== [])
        <x-filament::section :heading="__('Focus next')" compact>
            <ol class="space-y-3 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($review['focus_next'] as $index => $item)
                    <li>
                        <p class="font-medium text-gray-950 dark:text-white">{{ $index + 1 }}. {{ $item['what'] }}</p>
                        <p class="text-gray-600 dark:text-gray-300">{{ $item['location'] }} · {{ $item['why'] }}</p>
                        @if (($item['action_url'] ?? null) !== null)
                            <a href="{{ $item['action_url'] }}" class="mt-1 inline-block font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $item['action_label'] }}</a>
                        @endif
                    </li>
                @endforeach
            </ol>
        </x-filament::section>
    @endif

    <p class="text-xs text-gray-500 dark:text-gray-400">
        {{ __('Every statement in this review resolves to persisted Greplio evidence. Greplio does not claim to have created reviews, increased revenue or improved rankings.') }}
    </p>
</div>
