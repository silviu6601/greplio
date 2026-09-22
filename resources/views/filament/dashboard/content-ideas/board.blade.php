{{--
    Step 34C — the Content Ideas decision board.

    Three states, one card per location:
      READY FOR YOU   — a supported opportunity and Greplio already prepared the post
      WORTH PREPARING — a supported opportunity Greplio can prepare
      MONITORING      — nothing worth publishing right now

    Every field comes from the Step 34B truth contract: the prepared state is
    resolved, never inferred from an ID. No provider call happens on render.
--}}
@php
    $board = $this->board();
    $earlier = $this->earlierIdeas();
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        @if ($board['ready'] === [] && $board['worth'] === [] && $board['monitoring'] === [])
            <x-filament::section compact>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Add a location first and Greplio will look for something worth publishing.') }}
                </p>
            </x-filament::section>
        @endif

        {{-- READY FOR YOU --}}
        @if ($board['ready'] !== [])
            <section class="space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Ready for you') }}</h2>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Greplio found something worth publishing and prepared the post.') }}</p>
                </div>

                @foreach ($board['ready'] as $card)
                    @include('filament.dashboard.content-ideas.opportunity-card', ['card' => $card, 'tone' => 'ready'])
                @endforeach
            </section>
        @endif

        {{-- WORTH PREPARING --}}
        @if ($board['worth'] !== [])
            <section class="space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Worth preparing') }}</h2>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('A real opportunity for this location. Greplio can prepare the post.') }}</p>
                </div>

                @foreach ($board['worth'] as $card)
                    @include('filament.dashboard.content-ideas.opportunity-card', ['card' => $card, 'tone' => 'worth'])
                @endforeach
            </section>
        @endif

        {{-- MONITORING --}}
        @if ($board['monitoring'] !== [])
            <section class="space-y-3">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Monitoring') }}</h2>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing worth publishing right now — Greplio keeps watching.') }}</p>
                </div>

                @foreach ($board['monitoring'] as $card)
                    <div class="rounded-xl border border-gray-200 bg-white px-4 py-4 dark:border-white/10 dark:bg-gray-900">
                        <p class="font-semibold text-gray-950 dark:text-white">{{ $card['location'] }}</p>
                        <p class="mt-1 text-sm text-gray-700 dark:text-gray-200">{{ __('Nothing worth publishing right now.') }}</p>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Greplio is watching reviews, customer issues and business changes for a useful opportunity.') }}
                        </p>
                    </div>
                @endforeach
            </section>
        @endif

        {{-- EARLIER IDEAS --}}
        @if ($earlier !== [])
            <details class="rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-white/10 dark:bg-gray-900">
                <summary class="cursor-pointer text-sm font-medium text-gray-950 dark:text-white">
                    {{ __('Earlier ideas') }} <span class="text-gray-500 dark:text-gray-400">({{ count($earlier) }})</span>
                </summary>

                <ul class="mt-3 divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($earlier as $card)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <div class="min-w-0">
                                <p class="truncate text-sm text-gray-700 dark:text-gray-200">{{ $card['title'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $card['status_label'] }}</p>
                            </div>

                            <div class="flex items-center gap-2">
                                @if ($card['is_dismissed'])
                                    <x-filament::button size="xs" color="gray" wire:click="mountAction('reopenIdea', { idea: {{ $card['id'] }} })">
                                        {{ __('Bring back') }}
                                    </x-filament::button>
                                @else
                                    <x-filament::link :href="$card['action_url']" size="sm">
                                        {{ $card['action_label'] }}
                                    </x-filament::link>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
