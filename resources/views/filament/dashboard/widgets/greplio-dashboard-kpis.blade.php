@php
    $kpis = $this->kpis();
    $toneClasses = [
        'neutral' => 'text-gray-950 dark:text-white',
        'positive' => 'text-emerald-700 dark:text-emerald-400',
        'warning' => 'text-amber-700 dark:text-amber-400',
        'danger' => 'text-red-700 dark:text-red-400',
    ];
@endphp

<x-filament-widgets::widget>
    @if (! empty($kpis))
        <x-filament::section data-greplio-kpis>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('At a glance') }}</h2>
                    @if (filled($this->valueLine()))
                        <p class="mt-1 hidden text-xs text-gray-500 sm:block dark:text-gray-400" data-greplio-value-line>{{ $this->valueLine() }}</p>
                    @endif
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

            <div class="mt-4 grid grid-cols-2 gap-2.5 sm:mt-5 sm:gap-4 xl:grid-cols-4">
                @foreach ($kpis as $kpi)
                    <div
                        class="rounded-lg border border-gray-200 bg-gray-50/60 p-2.5 sm:p-4 dark:border-gray-800 dark:bg-white/5"
                        data-greplio-kpi="{{ $kpi['key'] }}"
                    >
                        <p class="text-xl font-semibold leading-none tracking-tight sm:text-3xl {{ $toneClasses[$kpi['tone']] ?? $toneClasses['neutral'] }}">
                            {{ $kpi['value'] }}
                        </p>
                        <p class="mt-1.5 text-xs font-medium text-gray-900 sm:mt-2 sm:text-sm dark:text-gray-100">{{ $kpi['label'] }}</p>
                        @if (filled($kpi['context'] ?? null))
                            <p class="mt-0.5 text-[11px] leading-snug text-gray-500 sm:mt-1 sm:text-xs dark:text-gray-400">{{ $kpi['context'] }}</p>
                        @endif
                    </div>
                @endforeach
            </div>

            @if (filled($this->valueLine()))
                <p class="mt-3 text-xs text-gray-500 sm:hidden dark:text-gray-400" data-greplio-value-line-mobile>{{ $this->valueLine() }}</p>
            @endif
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
