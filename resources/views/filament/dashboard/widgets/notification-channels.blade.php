<x-filament::section
    :heading="__('Delivery channels')"
    :description="__('Where Greplio can reach your team.')"
>
    <ul class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($this->channels() as $channel)
            <li class="rounded-lg border border-gray-200 px-3 py-2 dark:border-white/10">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-gray-950 dark:text-white">{{ $channel['label'] }}</span>
                    <span class="text-xs {{ in_array($channel['state'], [__('Not connected'), __('Not configured'), __('Not available')], true) ? 'text-gray-500 dark:text-gray-400' : 'text-teal-600 dark:text-teal-400' }}">
                        {{ $channel['state'] }}
                    </span>
                </div>
                @if ($channel['hint'] !== null)
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $channel['hint'] }}</p>
                @endif
            </li>
        @endforeach
    </ul>
</x-filament::section>
