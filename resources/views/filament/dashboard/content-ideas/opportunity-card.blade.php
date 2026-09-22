{{--
    One location's primary content opportunity.

    $card is produced by ContentIdeas::board(); $tone is 'ready' or 'worth'.
--}}
<div class="rounded-xl border border-gray-200 bg-white px-4 py-4 dark:border-white/10 dark:bg-gray-900">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                {{ $card['location'] }}
            </p>
            <p class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ $card['title'] }}</p>
        </div>

        @if ($tone === 'ready')
            <x-filament::badge color="success" icon="heroicon-m-check">
                {{ __('Greplio prepared the post') }}
            </x-filament::badge>
        @endif
    </div>

    <p class="mt-3 text-sm text-gray-700 dark:text-gray-200">
        <span class="font-medium text-gray-950 dark:text-white">{{ __('Why now') }}:</span>
        {{ $card['why_now'] }}
    </p>

    @if ($card['evidence'] !== [])
        <div class="mt-3 text-sm text-gray-700 dark:text-gray-200">
            <p class="font-medium text-gray-950 dark:text-white">{{ __('Evidence') }}:</p>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                @foreach ($card['evidence'] as $bullet)
                    <li>{{ $bullet }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="mt-4 flex flex-wrap items-center gap-2">
        <x-filament::button
            tag="a"
            :href="$card['action_url']"
            :color="$tone === 'ready' ? 'info' : 'primary'"
            size="sm"
        >
            {{ $card['action_label'] }}
        </x-filament::button>

        <x-filament::button size="sm" color="gray" wire:click="mountAction('ideaDetails', { idea: {{ $card['id'] }} })">
            {{ __('Details') }}
        </x-filament::button>

        @if ($tone === 'worth')
            <x-filament::button size="sm" color="gray" wire:click="mountAction('useLaterIdea', { idea: {{ $card['id'] }} })">
                {{ __('Use later') }}
            </x-filament::button>
        @endif

        <x-filament::button size="sm" color="gray" wire:click="mountAction('dismissIdea', { idea: {{ $card['id'] }} })">
            {{ __('Not relevant') }}
        </x-filament::button>
    </div>

    @if (($card['more'] ?? []) !== [])
        <div class="mt-4 border-t border-gray-100 pt-3 dark:border-white/10">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('More ideas for this location') }}</p>

            <ul class="mt-2 space-y-2">
                @foreach ($card['more'] as $idea)
                    <li class="flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-sm text-gray-700 dark:text-gray-200">{{ $idea['title'] }}</p>
                            @if (($idea['evidence'][0] ?? null) !== null)
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $idea['evidence'][0] }}</p>
                            @endif
                        </div>

                        <div class="flex items-center gap-2">
                            <x-filament::link :href="$idea['action_url']" size="sm">{{ $idea['action_label'] }}</x-filament::link>
                            <x-filament::button size="xs" color="gray" wire:click="mountAction('ideaDetails', { idea: {{ $idea['id'] }} })">
                                {{ __('Details') }}
                            </x-filament::button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
