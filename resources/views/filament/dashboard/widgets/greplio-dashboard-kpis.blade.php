@php
    $kpis = $this->kpis();
    $valueToneClasses = [
        'neutral' => 'text-gray-950 dark:text-white',
        'positive' => 'text-emerald-700 dark:text-emerald-400',
        'warning' => 'text-amber-700 dark:text-amber-400',
        'danger' => 'text-red-700 dark:text-red-400',
    ];
    $contextToneClasses = [
        'neutral' => 'text-gray-500 dark:text-gray-400',
        'positive' => 'text-emerald-700 dark:text-emerald-400',
        'warning' => 'text-amber-700 dark:text-amber-400',
        'danger' => 'text-red-700 dark:text-red-400',
    ];
    $directionMeta = [
        'up' => ['glyph' => '▲', 'word' => __('Up')],
        'down' => ['glyph' => '▼', 'word' => __('Down')],
        'flat' => ['glyph' => '—', 'word' => __('No change')],
    ];
@endphp

<x-filament-widgets::widget>
    @if (! empty($kpis))
        <section
            data-greplio-kpis
            class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('At a glance') }}</h2>
                </div>

                <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                    <span>{{ __('Trend period') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="trendPeriod" aria-label="{{ __('Trend period') }}" data-greplio-period-selector>
                            @foreach ($this->periodOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            </div>

            <div class="mt-3 grid grid-cols-2 gap-2.5 sm:gap-3 xl:grid-cols-4">
                @foreach ($kpis as $kpi)
                    @php
                        $valueTone = $kpi['key'] === 'low_star' ? $kpi['tone'] : 'neutral';
                        $contextTone = $kpi['semantic'] ?? $kpi['tone'] ?? 'neutral';
                        $direction = $kpi['direction'] ?? null;
                        // The flat context already states "No change"; only
                        // up/down movements need an extra arrow + word.
                        $movement = in_array($direction, ['up', 'down'], true) ? ($directionMeta[$direction] ?? null) : null;
                    @endphp
                    <div
                        class="rounded-lg border border-gray-200 bg-gray-50/60 p-2 sm:p-3.5 dark:border-gray-800 dark:bg-white/5"
                        data-greplio-kpi="{{ $kpi['key'] }}"
                    >
                        <p class="text-xl font-semibold leading-none tracking-tight sm:text-3xl {{ $valueToneClasses[$valueTone] ?? $valueToneClasses['neutral'] }}">
                            {{ $kpi['value'] }}
                        </p>
                        <p class="mt-1.5 text-xs font-medium text-gray-900 sm:mt-2 sm:text-sm dark:text-gray-100">{{ $kpi['label'] }}</p>
                        @if (filled($kpi['context'] ?? null))
                            <p
                                class="mt-0.5 text-[11px] leading-snug sm:mt-1 sm:text-xs {{ $contextToneClasses[$contextTone] ?? $contextToneClasses['neutral'] }}"
                                @if (filled($kpi['tooltip'] ?? null)) title="{{ $kpi['tooltip'] }}" @endif
                                data-greplio-kpi-context="{{ $kpi['key'] }}"
                            >
                                @if ($movement !== null)
                                    <span class="sr-only">{{ $movement['word'] }}. </span>
                                    <span aria-hidden="true">{{ $movement['glyph'] }}</span>
                                @endif
                                {{ $kpi['context'] }}
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>

        </section>
    @endif
</x-filament-widgets::widget>
