@php($brief = $this->brief())

<div class="grid gap-4 lg:grid-cols-3" style="grid-column: 1 / -1;">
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
