<x-filament-panels::page>
    @php($range = $this->range())
    @php($events = $this->events())

    <x-filament::section>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-filament::button size="sm" color="gray" wire:click="previousMonth">←</x-filament::button>
                <span class="text-lg font-semibold">{{ $range['label'] }}</span>
                <x-filament::button size="sm" color="gray" wire:click="nextMonth">→</x-filament::button>
            </div>
            <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                <x-filament::badge color="gray">{{ __('Social post') }}</x-filament::badge>
                <x-filament::badge color="primary">{{ __('Blog article') }}</x-filament::badge>
            </div>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
            @foreach ($this->days() as $day)
                @php($key = $day->format('Y-m-d'))
                <div class="min-h-[120px] rounded-xl border border-gray-200 p-3 dark:border-white/10">
                    <div class="flex items-center justify-between">
                        <span class="text-sm font-semibold">{{ $day->format('j') }}</span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $day->translatedFormat('D') }}</span>
                    </div>
                    <div class="mt-2 space-y-2">
                        @foreach ($events[$key] ?? [] as $event)
                            <a href="{{ $event['url'] }}" class="block rounded-lg border border-gray-200 px-2 py-1 text-xs hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/5">
                                <div class="font-medium">{{ \Illuminate\Support\Str::limit($event['title'], 42) }}</div>
                                <div class="mt-1">
                                    <x-filament::badge :color="$this->statusColour($event['status'])" size="xs">
                                        {{ $event['type'] === 'blog' ? __('Blog') : $event['status'] }}
                                    </x-filament::badge>
                                </div>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
