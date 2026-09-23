@php($brief = $this->brief())

<div class="grid gap-4 lg:grid-cols-3" style="grid-column: 1 / -1;">
    <x-filament::section :heading="__('What Greplio handled')" class="lg:col-span-2">
        @if (($brief['handled'] ?? []) === [])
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
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Last 7 days. Prepared work is listed separately from completed work.') }}</p>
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

    @if (($brief['watching'] ?? []) !== [])
        <x-filament::section :heading="__('Watching')" class="lg:col-span-2">
            <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($brief['watching'] as $item)
                    <li>
                        <span class="font-medium text-gray-950 dark:text-white">{{ $item['location_name'] }}</span>
                        — {{ $item['title'] }}
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    @if (($brief['latest_report'] ?? null) !== null)
        <x-filament::section :heading="__('Latest report')">
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ $brief['latest_report']['label'] }} · {{ $brief['latest_report']['period'] }}
            </p>
            @if ($brief['latest_report']['cta_url'] ?? $brief['latest_report']['url'])
                <x-filament::button tag="a" :href="$brief['latest_report']['cta_url'] ?? $brief['latest_report']['url']" size="sm" color="gray" class="mt-2">
                    {{ __('View report') }}
                </x-filament::button>
            @endif
        </x-filament::section>
    @endif
</div>
