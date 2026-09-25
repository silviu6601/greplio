@php
    $statistics = $this->statistics();
    $kpis = $statistics['kpis'] ?? [];
    $locations = $statistics['locations'] ?? [];

    $toneClasses = [
        'positive' => 'text-emerald-700 dark:text-emerald-400',
        'warning' => 'text-amber-700 dark:text-amber-400',
        'danger' => 'text-red-700 dark:text-red-400',
        'neutral' => 'text-gray-500 dark:text-gray-400',
    ];
    $directionGlyphs = ['up' => '▲', 'down' => '▼'];

    $formatPercent = static function (?float $percent): string {
        if ($percent === null) {
            return '—';
        }

        return ($percent > 0 ? '+' : ($percent < 0 ? '−' : '')).number_format(abs($percent), 1, '.', '').'%';
    };
    $formatChange = static function (float|int|null $value, int $precision = 2): string {
        if ($value === null) {
            return '—';
        }

        if (abs((float) $value) < 0.0001) {
            return '0.00';
        }

        return ($value > 0 ? '+' : '−').number_format(abs((float) $value), $precision, '.', '');
    };
@endphp

<x-filament-widgets::widget>
    <div class="space-y-4">
        <x-filament::section data-greplio-portfolio-snapshot>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Portfolio snapshot') }}</h2>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Ratings, reviews and QR scans for the selected period, compared with the previous one.') }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        x-on:click="$dispatch('open-modal', { id: 'greplio-portfolio-statistics' })"
                        class="fi-link fi-color-primary inline-flex cursor-pointer items-center gap-1 text-sm font-medium underline-offset-2 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                        data-greplio-statistics-trigger
                    >
                        <x-filament::icon icon="heroicon-o-table-cells" class="h-4 w-4" />
                        {{ __('View statistics') }}
                    </button>

                    <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                        <span>{{ __('Period') }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select
                                wire:model.live="statisticsPeriod"
                                aria-label="{{ __('Statistics period') }}"
                                data-greplio-statistics-period
                            >
                                @foreach ($this->periodOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                </div>
            </div>

            @if (! ($statistics['has_locations'] ?? false))
                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Add a location to see rating, review and QR scan statistics.') }}
                </p>
            @else
                <div class="mt-3 grid grid-cols-2 gap-2.5 sm:gap-3 lg:grid-cols-4">
                    @foreach ($kpis as $kpi)
                        @php
                            $tone = $toneClasses[$kpi['semantic'] ?? 'neutral'] ?? $toneClasses['neutral'];
                            $glyph = $directionGlyphs[$kpi['direction'] ?? ''] ?? null;
                        @endphp
                        <div
                            class="rounded-lg border border-gray-200 bg-gray-50/60 px-3 py-2.5 dark:border-gray-800 dark:bg-white/5"
                            data-greplio-metric="{{ $kpi['key'] }}"
                            title="{{ $kpi['tooltip'] ?? '' }}"
                        >
                            <p class="text-base font-semibold leading-tight tracking-tight text-gray-950 sm:text-xl dark:text-white">
                                {{ $kpi['value'] }}
                            </p>
                            <p class="mt-0.5 text-xs font-medium text-gray-900 dark:text-gray-100">{{ $kpi['label'] }}</p>
                            <p class="mt-0.5 text-[11px] leading-snug {{ $tone }}">
                                @if ($glyph !== null)
                                    <span aria-hidden="true">{{ $glyph }}</span>
                                @endif
                                {{ $kpi['context'] }}
                            </p>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        <x-filament::modal
            id="greplio-portfolio-statistics"
            width="7xl"
            :heading="__('Statistics by location')"
            :description="__('The same period and scope as the portfolio snapshot. Change is measured against the previous period.')"
        >
            <div class="overflow-x-auto" data-greplio-statistics-table>
                <table class="w-full min-w-[46rem] border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th scope="col" class="py-2 pr-3">{{ __('Location') }}</th>
                            <th scope="col" class="px-3 py-2 text-right">{{ __('Rating') }}</th>
                            <th scope="col" class="px-3 py-2 text-right">{{ __('Rating change') }}</th>
                            <th scope="col" class="px-3 py-2 text-right">{{ __('Google reviews') }}</th>
                            <th scope="col" class="px-3 py-2 text-right" title="{{ __('Official review total growth in the selected period.') }}">{{ __('Review growth') }}</th>
                            <th scope="col" class="px-3 py-2 text-right" title="{{ __('QR scans in the selected period.') }}">{{ __('QR scans') }}</th>
                            <th scope="col" class="px-3 py-2 text-right" title="{{ __('QR scan change against the previous period.') }}">{{ __('QR change') }}</th>
                            <th scope="col" class="py-2 pl-3 text-right">{{ __('New reviews') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($locations as $row)
                            <tr class="border-b border-gray-100 last:border-0 dark:border-white/5" data-greplio-statistics-location="{{ $row['location_id'] }}">
                                <td class="py-2.5 pr-3">
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $row['location_name'] }}</span>
                                    @if (filled($row['city']))
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $row['city'] }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums text-gray-950 dark:text-white">
                                    {{ $row['rating'] === null ? '—' : number_format((float) $row['rating'], 2, '.', '') }}
                                </td>
                                <td @class(['px-3 py-2.5 text-right tabular-nums', $toneClasses[$this->changeTone($row['rating_change'], 0.005)]])>
                                    {{ $formatChange($row['rating_change']) }}
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums text-gray-950 dark:text-white">
                                    {{ $row['total_reviews'] === null ? '—' : number_format((int) $row['total_reviews']) }}
                                </td>
                                <td @class(['px-3 py-2.5 text-right tabular-nums', $toneClasses[$this->changeTone($row['review_growth_percent'], 0.05)]])>
                                    <span title="{{ __('Previous period: :value', ['value' => $row['start_total_reviews'] === null ? '—' : number_format((int) $row['start_total_reviews'])]) }}">
                                        {{ $formatPercent($row['review_growth_percent']) }}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums">
                                    @if ($row['qr_measured'])
                                        <span class="text-gray-950 dark:text-white">{{ number_format((int) $row['qr_scans']) }}</span>
                                    @else
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Not measured') }}</span>
                                    @endif
                                </td>
                                <td @class(['px-3 py-2.5 text-right tabular-nums', $toneClasses[$this->changeTone($row['qr_scans_percent'], 0.05)]])>
                                    <span title="{{ __('Previous period: :value', ['value' => number_format((int) $row['qr_scans_previous']).' '.($row['qr_scans_previous'] === 1 ? __('scan') : __('scans'))]) }}">
                                        {{ $row['qr_measured'] ? $formatPercent($row['qr_scans_percent']) : '—' }}
                                    </span>
                                </td>
                                <td class="py-2.5 pl-3 text-right tabular-nums text-gray-950 dark:text-white">
                                    {{ number_format((int) $row['reviews_observed']) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::modal>
    </div>
</x-filament-widgets::widget>
