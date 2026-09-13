@php
    $details = $this->locationDetails();
    $barColors = [
        5 => 'bg-emerald-600',
        4 => 'bg-emerald-400',
        3 => 'bg-amber-500',
        2 => 'bg-orange-500',
        1 => 'bg-red-600',
    ];
    $statusToneClasses = [
        'positive' => 'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/30',
        'warning' => 'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30',
        'danger' => 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/30',
        'neutral' => 'bg-gray-50 text-gray-700 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10',
    ];
@endphp

<x-filament-widgets::widget>
    <x-filament::section data-greplio-all-locations>
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <div>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('All locations') }}</h2>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Sorted with the locations that need attention first. Open a location for its full reputation picture.') }}
                </p>
            </div>
        </div>

        <div class="mt-3">
            {{ $this->table }}
        </div>

        @if (count($details) > 1)
            <div class="mt-6" data-greplio-location-details>
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Location details') }}</h3>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Collapsed by default — open only the location you care about.') }}</p>

                <div class="mt-3 space-y-2">
                    @foreach ($details as $detail)
                        <details
                            class="group rounded-lg border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900"
                            data-greplio-location-detail="{{ $detail['location_id'] }}"
                        >
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3">
                                <span class="flex min-w-0 items-center gap-3">
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $detail['name'] }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">
                                            {{ $detail['rating_label'] }} {{ __('rating') }} · {{ $detail['total_reviews_label'] }} {{ __('reviews') }}
                                        </span>
                                    </span>
                                </span>
                                <span class="flex shrink-0 items-center gap-2">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $statusToneClasses[$detail['status_tone']] ?? $statusToneClasses['neutral'] }}">
                                        {{ $detail['status_label'] }}
                                    </span>
                                    <span class="text-xs text-gray-500 group-open:hidden dark:text-gray-400">{{ __('Show details') }}</span>
                                    <span class="hidden text-xs text-gray-500 group-open:inline dark:text-gray-400">{{ __('Hide details') }}</span>
                                </span>
                            </summary>

                            <div class="grid gap-5 border-t border-gray-100 px-4 py-4 lg:grid-cols-3 dark:border-white/10">
                                <div>
                                    <h4 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Reputation') }}</h4>
                                    <dl class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                        <div class="flex justify-between gap-3"><dt>{{ __('Current rating') }}</dt><dd class="tabular-nums">{{ $detail['rating_label'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Rating change') }}</dt><dd class="tabular-nums">{{ $detail['rating_change_label'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Total reviews') }}</dt><dd class="tabular-nums">{{ $detail['total_reviews_label'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('New reviews') }}</dt><dd class="tabular-nums">{{ $detail['new_reviews_label'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Review growth') }}</dt><dd class="tabular-nums">{{ $detail['growth_label'] }}</dd></div>
                                    </dl>
                                </div>

                                <div>
                                    <h4 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Customer attention') }}</h4>
                                    <dl class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                        <div class="flex justify-between gap-3"><dt>{{ __('Low-star reviews') }}</dt><dd class="tabular-nums">{{ $detail['low_star_label'] }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Reviews needing replies') }}</dt><dd class="tabular-nums">{{ number_format($detail['unanswered_reviews']) }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Open review alerts') }}</dt><dd class="tabular-nums">{{ number_format($detail['open_risk_alerts']) }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Replies waiting for approval') }}</dt><dd class="tabular-nums">{{ number_format($detail['pending_reply_drafts']) }}</dd></div>
                                    </dl>
                                </div>

                                <div>
                                    <h4 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Greplio work') }}</h4>
                                    <dl class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                        <div class="flex justify-between gap-3"><dt>{{ __('Replies prepared') }}</dt><dd class="tabular-nums">{{ number_format($detail['replies_prepared']) }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Google posts prepared') }}</dt><dd class="tabular-nums">{{ number_format($detail['posts_prepared']) }}</dd></div>
                                        <div class="flex justify-between gap-3"><dt>{{ __('Posts published') }}</dt><dd class="tabular-nums">{{ number_format($detail['posts_published']) }}</dd></div>
                                    </dl>
                                </div>

                                <div class="lg:col-span-3">
                                    <h4 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Review distribution') }}</h4>
                                    <div class="mt-2 space-y-1.5">
                                        @foreach ($detail['star_rows'] as $starRow)
                                            <div class="flex items-center gap-3 text-xs text-gray-600 dark:text-gray-300">
                                                <span class="w-8 shrink-0 font-medium text-gray-900 dark:text-gray-100">{{ $starRow['star'] }}★</span>
                                                <span class="h-2 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                                    <span class="block h-2 rounded-full {{ $barColors[$starRow['star']] ?? 'bg-gray-400' }}" style="width: {{ number_format((float) ($starRow['percent'] ?? 0), 1, '.', '') }}%;"></span>
                                                </span>
                                                <span class="w-28 shrink-0 text-right tabular-nums">
                                                    {{ number_format($starRow['count']) }} · {{ number_format((float) $starRow['percent'], 1, '.', '') }}%
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </details>
                    @endforeach
                </div>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
