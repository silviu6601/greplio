@php($brief = $this->brief())
@php($managerActivity = $brief['manager_activity'] ?? ['rows' => [], 'url' => null, 'window_label' => null])

<div class="grid gap-4 lg:grid-cols-3" style="grid-column: 1 / -1;">
    <x-filament::section :heading="__('What Greplio handled')" class="lg:col-span-2">
        @if (($brief['handled'] ?? []) === [] && ($managerActivity['rows'] ?? []) === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing completed in this period yet.') }}</p>
        @else
            <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($brief['handled'] as $row)
                    <li class="flex items-baseline justify-between gap-3">
                        <span>{{ $row['label'] }}</span>
                        <span class="font-medium text-gray-950 dark:text-white">{{ $row['count'] }}</span>
                    </li>
                @endforeach
            </ul>
            @if (($managerActivity['rows'] ?? []) !== [])
                <p class="mt-3 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Checked automatically') }}</p>
                <ul class="mt-1 space-y-1 text-sm text-gray-700 dark:text-gray-200">
                    @foreach ($managerActivity['rows'] as $row)
                        <li>{{ $row['summary'] }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                <span>{{ __('Last 7 days. Prepared work is listed separately from completed work.') }}</span>
                @if (($managerActivity['url'] ?? null) !== null)
                    <a href="{{ $managerActivity['url'] }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('View activity') }}</a>
                @endif
            </div>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('What changed')">
        @if (($brief['what_changed'] ?? []) === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No material change recorded.') }}</p>
        @else
            <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($brief['what_changed'] as $row)
                    <li>{{ $row['label'] }}</li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

</div>
