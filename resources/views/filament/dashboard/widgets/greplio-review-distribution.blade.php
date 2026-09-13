@php
    $distribution = $this->distribution();
    $rows = $distribution['rows'] ?? [];
    $total = (int) ($distribution['total'] ?? 0);
    $barColors = [
        5 => 'bg-emerald-600',
        4 => 'bg-emerald-400',
        3 => 'bg-amber-500',
        2 => 'bg-orange-500',
        1 => 'bg-red-600',
    ];
@endphp

<x-filament-widgets::widget>
    @if (! empty($distribution))
        <x-filament::section data-greplio-review-distribution>
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Current review distribution') }}</h2>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('All-time Google reviews from the latest profile data.') }}
                        @if (($distribution['coverage_locations'] ?? 0) < ($distribution['coverage_total'] ?? 0))
                            {{ __('Based on :covered of :total locations with Google review distribution.', [
                                'covered' => $distribution['coverage_locations'],
                                'total' => $distribution['coverage_total'],
                            ]) }}
                        @endif
                        @if (($distribution['period_low_star_percent'] ?? null) !== null)
                            {{ __(':period: :percent% of observed reviews were 1–2★.', [
                                'period' => $distribution['period_label'],
                                'percent' => $distribution['period_low_star_percent'],
                            ]) }}
                        @endif
                    </p>
                </div>
            </div>

            @if ($total === 0)
                <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('No Google review distribution is available yet. Greplio will show it as soon as profile data is imported.') }}
                </p>
            @else
                <div class="mt-4 grid gap-6 lg:grid-cols-3 lg:items-center">
                    <div class="flex items-center justify-center">
                        <div
                            class="relative h-40 w-40 rounded-full"
                            style="background: {{ $this->donutGradient() }};"
                            role="img"
                            aria-label="{{ $distribution['aria_label'] }}"
                            data-greplio-distribution-donut
                        >
                            <div class="absolute inset-6 flex flex-col items-center justify-center rounded-full bg-white text-center dark:bg-gray-900">
                                <span class="text-2xl font-semibold text-gray-950 dark:text-white">{{ number_format($total) }}</span>
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Total reviews') }}</span>
                            </div>
                        </div>
                    </div>

                    <dl class="lg:col-span-2 space-y-2.5" data-greplio-distribution-bars>
                        @foreach ($rows as $row)
                            <div class="flex items-center gap-3 text-sm" data-greplio-star-row="{{ $row['star'] }}">
                                <dt class="w-8 shrink-0 font-medium text-gray-900 dark:text-gray-100">{{ $row['star'] }}★</dt>
                                <dd class="flex min-w-0 flex-1 items-center gap-3">
                                    <div class="h-2 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                        <div
                                            class="h-2 rounded-full {{ $barColors[$row['star']] ?? 'bg-gray-400' }}"
                                            style="width: {{ number_format((float) ($row['percent'] ?? 0), 1, '.', '') }}%;"
                                        ></div>
                                    </div>
                                    <span class="w-32 shrink-0 text-right tabular-nums text-gray-600 dark:text-gray-300">
                                        {{ number_format($row['count']) }} · {{ number_format((float) $row['percent'], 1, '.', '') }}%
                                    </span>
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
