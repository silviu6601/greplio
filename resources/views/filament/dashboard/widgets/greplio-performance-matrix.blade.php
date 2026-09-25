@php
    $matrix = $this->matrix();
    $periods = $matrix['periods'] ?? [];
    $categories = $this->visibleCategories();
    $currentStatus = $matrix['current_status'] ?? [];
    $toneClasses = [
        'positive' => 'text-emerald-700 dark:text-emerald-400',
        'warning' => 'text-amber-700 dark:text-amber-400',
        'neutral' => 'text-gray-500 dark:text-gray-400',
    ];
    $glyphs = ['up' => '↑', 'down' => '↓', 'flat' => '—'];
    $columnCount = 1 + count($periods);
@endphp

<x-filament-widgets::widget>
    <div class="space-y-4">
        <x-filament::section data-greplio-performance-matrix>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Performance over time') }}</h2>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('See how your reputation, review growth and Google activity are changing.') }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        x-on:click="$dispatch('open-modal', { id: 'greplio-performance-definitions' })"
                        class="fi-link fi-color-primary inline-flex cursor-pointer items-center gap-1 text-sm font-medium underline-offset-2 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                        data-greplio-matrix-definitions-trigger
                    >
                        <x-filament::icon icon="heroicon-o-question-mark-circle" class="h-4 w-4" />
                        {{ __('How are these calculated?') }}
                    </button>

                    <label class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                        <span>{{ __('Locations') }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select
                                wire:model.live="matrixLocationId"
                                aria-label="{{ __('Performance locations') }}"
                                data-greplio-matrix-location
                            >
                                <option value="">{{ __('All locations') }}</option>
                                @foreach ($this->locationOptions() as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                </div>
            </div>

            @if (! ($matrix['has_locations'] ?? false))
                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Add a location to see performance over time.') }}
                </p>
            @else
                {{-- Compact current-state strip: the "what is true now" facts. --}}
                <div class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6" data-greplio-matrix-current-status>
                    @foreach ($currentStatus as $item)
                        <div
                            class="rounded-lg border border-gray-200 bg-gray-50/70 px-3 py-2 dark:border-white/10 dark:bg-white/5"
                            data-greplio-current-status-item="{{ $item['key'] }}"
                        >
                            <p class="text-lg font-semibold leading-tight tabular-nums text-gray-950 dark:text-white">{{ $item['value'] }}</p>
                            <p class="mt-0.5 text-[11px] leading-tight text-gray-500 dark:text-gray-400">{{ $item['label'] }}</p>
                        </div>
                    @endforeach
                </div>

                {{-- Category filter chips --}}
                <div class="mt-3 flex flex-wrap gap-2" data-greplio-matrix-category-chips>
                    @foreach ($this->categoryOptions() as $key => $label)
                        <button
                            type="button"
                            wire:click="selectCategory('{{ $key }}')"
                            @class([
                                'rounded-full border px-3 py-1 text-xs font-medium',
                                'border-primary-600 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $matrixCategory === $key,
                                'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-white/10 dark:text-gray-300' => $matrixCategory !== $key,
                            ])
                            data-greplio-matrix-category-chip="{{ $key }}"
                        >{{ $label }}</button>
                    @endforeach
                </div>

                {{-- Mobile: one period column at a time. Desktop keeps all columns. --}}
                <div class="mt-3 flex flex-wrap gap-2 md:hidden" data-greplio-matrix-period-chips>
                    @foreach ($periods as $period)
                        <button
                            type="button"
                            wire:click="selectPeriod('{{ $period['key'] }}')"
                            @class([
                                'rounded-full border px-3 py-1 text-xs font-medium',
                                'border-primary-600 bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $period['key'] === $matrixPeriod,
                                'border-gray-200 text-gray-600 dark:border-white/10 dark:text-gray-300' => $period['key'] !== $matrixPeriod,
                            ])
                        >{{ $period['label'] }}</button>
                    @endforeach
                </div>

                <div class="mt-3 overflow-x-auto md:overflow-visible">
                    <table class="w-full border-collapse text-sm" data-greplio-performance-table>
                        <thead>
                            <tr class="text-left">
                                <th scope="col" class="sticky top-0 left-0 z-20 border-b border-gray-200 bg-white py-2.5 pr-3 text-xs font-semibold uppercase tracking-wide text-gray-600 dark:border-white/10 dark:bg-gray-900 dark:text-gray-300">{{ __('Metric') }}</th>
                                @foreach ($periods as $period)
                                    <th
                                        scope="col"
                                        @class(['sticky top-0 z-10 border-b border-gray-200 bg-white px-3 py-2.5 text-right text-xs font-semibold uppercase tracking-wide text-gray-600 dark:border-white/10 dark:bg-gray-900 dark:text-gray-300', 'md:table-cell' => $period['key'] !== $matrixPeriod, 'hidden' => $period['key'] !== $matrixPeriod])
                                        title="{{ ($period['long'] ?? '').' · '.($period['range'] ?? '') }}"
                                        data-greplio-matrix-column="{{ $period['key'] }}"
                                    >{{ $period['label'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($categories as $category)
                                <tr class="border-t-2 border-gray-200 dark:border-white/10" data-greplio-matrix-category="{{ $category['key'] }}">
                                    <td colspan="{{ $columnCount }}" class="bg-gray-100/80 px-3 py-2 text-[11px] font-semibold uppercase tracking-wider text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                        {{ $category['label'] }}
                                    </td>
                                </tr>

                                @foreach ($category['metrics'] as $row)
                                    <tr class="border-b border-gray-100 last:border-0 dark:border-white/5" data-greplio-metric-row="{{ $row['key'] }}">
                                        <td class="sticky left-0 z-10 bg-white py-3 pr-3 align-top dark:bg-gray-900" title="{{ $row['tooltip'] ?? '' }}">
                                            <span @class(['block text-sm', 'font-semibold text-gray-950 dark:text-white' => ! ($row['secondary'] ?? false), 'font-medium text-gray-600 dark:text-gray-300' => $row['secondary'] ?? false])>
                                                {{ $row['label'] }}
                                            </span>
                                            @if (filled($row['current'] ?? null))
                                                <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ __('Now :value', ['value' => $row['current']]) }}</span>
                                            @endif
                                        </td>

                                        @foreach ($periods as $period)
                                            @php $cell = $row['cells'][$period['key']] ?? []; @endphp
                                            <td
                                                @class([
                                                    'px-3 py-3 text-right align-top',
                                                    'md:table-cell' => $period['key'] !== $matrixPeriod,
                                                    'hidden' => $period['key'] !== $matrixPeriod,
                                                ])
                                                title="{{ $cell['tooltip'] ?? '' }}"
                                                data-greplio-matrix-cell="{{ $row['key'] }}:{{ $period['key'] }}"
                                            >
                                                @if (($cell['state'] ?? null) === 'not_enough_history')
                                                    <span class="text-xs text-gray-400 dark:text-gray-500">{{ __('Not enough history') }}</span>
                                                @elseif (($cell['state'] ?? null) === 'not_measured')
                                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Not measured') }}</span>
                                                @elseif (($cell['state'] ?? null) === 'snapshot')
                                                    <span class="text-gray-300 dark:text-gray-600">—</span>
                                                @else
                                                    @if (filled($cell['value'] ?? null))
                                                        <span class="block text-base font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $cell['value'] }}</span>
                                                    @endif
                                                    @if (filled($cell['change'] ?? null))
                                                        <span @class(['mt-0.5 block text-xs leading-tight', $toneClasses[$cell['semantic']] ?? $toneClasses['neutral']])>
                                                            <span aria-hidden="true">{{ $glyphs[$cell['direction'] ?? 'flat'] ?? $glyphs['flat'] }}</span>
                                                            {{ $cell['change'] }}
                                                        </span>
                                                    @endif
                                                    @if ($cell['partial'] ?? false)
                                                        <span
                                                            class="mt-1 inline-flex items-center rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-700 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30"
                                                            title="{{ $cell['tooltip'] ?? '' }}"
                                                        >{{ __('Partial history') }}</span>
                                                    @endif
                                                    @if (blank($cell['value'] ?? null) && blank($cell['change'] ?? null))
                                                        <span class="text-gray-300 dark:text-gray-600">—</span>
                                                    @endif
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="mt-2 text-[11px] text-gray-500 dark:text-gray-400">
                    {{ __('Every period is compared with the same-length period before it. "Partial history" means Greplio has not been recording that metric for the whole period.') }}
                </p>
            @endif
        </x-filament::section>

        <x-filament::modal
            id="greplio-performance-definitions"
            width="lg"
            :heading="__('How are these calculated?')"
        >
            <ul class="list-disc space-y-2 pl-5 text-sm text-gray-700 dark:text-gray-300">
                @foreach (($matrix['definitions'] ?? []) as $definition)
                    <li>{{ $definition }}</li>
                @endforeach
            </ul>
        </x-filament::modal>
    </div>
</x-filament-widgets::widget>
