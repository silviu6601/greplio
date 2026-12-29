@php
    $item = $row['model'];
    $muted = 'text-sm text-gray-600 dark:text-gray-400';
    $date = fn (?string $at): string => $at ? \Illuminate\Support\Carbon::parse($at)->isoFormat('LL') : __('never');
@endphp
            <div wire:key="opportunity-{{ $item->id }}" class="space-y-3">
                <p class="text-sm text-gray-800 dark:text-gray-200">{{ $item->summary }}</p>
                <p class="{{ $muted }}"><strong>{{ __('Why it matters:') }}</strong> {{ $item->why_it_matters }}</p>
                <p class="{{ $muted }}"><strong>{{ __('Next step:') }}</strong> {{ $item->recommended_improvement }}</p>

                @if (data_get($item->evidence, 'advice.note'))
                    <p class="text-sm text-gray-800 dark:text-gray-200"><strong>{{ __('For your business:') }}</strong> {{ $item->evidence['advice']['note'] }}</p>
                @endif
                @if (data_get($item->evidence, 'simulated'))
                    <x-filament::badge color="danger">{{ __('Based on simulated test data') }}</x-filament::badge>
                @endif

                <details class="text-sm text-gray-600 dark:text-gray-400">
                    <summary class="min-h-11 cursor-pointer py-2 font-semibold">{{ __('Evidence') }}</summary>
                    <ul class="list-inside list-disc space-y-1">
                        @if (data_get($item->evidence, 'measured_at'))
                            <li>{{ __('Map measured :date, :points points, :km km around you.', ['date' => $date($item->evidence['measured_at']), 'points' => $item->evidence['points'], 'km' => round($item->evidence['radius_meters'] / 1000, 1)]) }}</li>
                            <li>{{ __('Search intent: :intent', ['intent' => str_replace('_', ' ', $item->evidence['intent'])]) }}</li>
                        @endif
                        @if (data_get($item->evidence, 'competitor'))
                            <li>{{ $item->evidence['competitor']['name'] }}: {{ __(':reviews reviews, rating :rating', ['reviews' => $item->evidence['competitor']['review_count'] ?? __('unknown'), 'rating' => $item->evidence['competitor']['rating'] ?? __('unknown')]) }}</li>
                        @endif
                        @foreach ((array) data_get($item->evidence, 'competitors', []) as $competitor)
                            <li>{{ $competitor['name'] }}: {{ __(':reviews reviews', ['reviews' => $competitor['review_count']]) }}</li>
                        @endforeach
                        @if (data_get($item->evidence, 'quote'))
                            <li>{{ __('Your website says:') }} “{{ $item->evidence['quote'] }}”</li>
                        @endif
                        <li>{{ __('Evidence dated :date.', ['date' => $item->evidence_freshness_at?->isoFormat('LL')]) }}</li>
                    </ul>
                </details>

                @if ($row['prepared'])
                    <div class="rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                        <p class="font-semibold text-gray-700 dark:text-gray-300">{{ __('Prepared for you: :title', ['title' => $row['prepared']['title']]) }}</p>
                        <p class="mt-1 whitespace-pre-line text-gray-800 dark:text-gray-200">{{ $row['prepared']['text'] }}</p>
                        <p class="mt-1 text-gray-500 dark:text-gray-400">{{ __('Before approving, check that everything it names is something you offer. Nothing is published.') }}</p>
                    </div>
                @endif

                <p class="text-sm font-semibold text-gray-700 dark:text-gray-300">
                    {{ __('Status:') }} {{ $row['status']['label'] }}
                    @if ($row['status']['follow_up'])
                        · {{ __('I will check again around :date.', ['date' => $date($row['status']['follow_up'])]) }}
                    @endif
                </p>

                @if ($manage)
                    <div class="flex flex-wrap gap-2">
                        @if (in_array($row['status']['state'], ['needs_confirmation', 'deferred'], true))
                            <x-filament::button size="sm" class="min-h-11" wire:click="answer({{ $item->id }}, 'yes')" wire:loading.attr="disabled">{{ $item->type === 'information_inconsistency' ? __('Yes, we are open') : (data_get($item->evidence, 'source') === 'category' ? __('Yes, it describes us') : __('Yes, we offer it')) }}</x-filament::button>
                            <x-filament::button size="sm" class="min-h-11" color="gray" wire:click="answer({{ $item->id }}, 'no')" wire:loading.attr="disabled">{{ __('No') }}</x-filament::button>
                            <x-filament::button size="sm" class="min-h-11" color="gray" wire:click="answer({{ $item->id }}, 'later')" wire:loading.attr="disabled">{{ __('Ask me later') }}</x-filament::button>
                        @endif
                        @if ($item->type === 'unconfirmed_service' && data_get($item->evidence, 'source') !== 'category' && $location->isGoogleConnected() && in_array($row['status']['state'], ['prepared', 'approved'], true))
                            <x-filament::button size="sm" class="min-h-11" wire:click="prepareChange({{ $item->id }})" wire:loading.attr="disabled">{{ __('Prepare the profile change') }}</x-filament::button>
                        @endif
                        @if (in_array($row['status']['state'], ['prepared', 'declined'], true))
                            <x-filament::button size="sm" class="min-h-11" wire:click="decide({{ $item->id }}, true)" wire:loading.attr="disabled">{{ __('Approve this wording') }}</x-filament::button>
                        @endif
                        @if (in_array($row['status']['state'], ['prepared', 'approved'], true))
                            <x-filament::button size="sm" class="min-h-11" color="gray" wire:click="decide({{ $item->id }}, false)" wire:loading.attr="disabled">{{ __('Decline') }}</x-filament::button>
                        @endif
                    </div>
                @endif
            </div>
