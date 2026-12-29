@props([
    'channels',
    'connectedChannelIds' => [],
    'longList' => false,
])

<div class="space-y-3">
    @if ($longList)
        <div>
            <label for="google-business-search" class="greplio-field-label">
                {{ __('Search businesses') }}
            </label>
            <x-filament::input.wrapper class="mt-1">
                <x-filament::input
                    id="google-business-search"
                    type="search"
                    wire:model.live.debounce.300ms="channelSearch"
                    placeholder="{{ __('Business name or address') }}"
                />
            </x-filament::input.wrapper>
        </div>
    @endif

    @if ($channels !== [])
        <ul class="greplio-card divide-y divide-gray-200 dark:divide-white/10" aria-label="{{ __('Google Business Profiles') }}">
            @foreach ($channels as $channel)
                <li class="flex flex-wrap items-center gap-3 py-3" wire:key="google-business-option-{{ $channel['id'] }}">
                    @if ($channel['avatar_url'] ?? null)
                        <img src="{{ $channel['avatar_url'] }}" alt="" class="h-10 w-10 shrink-0 rounded-lg object-cover" referrerpolicy="no-referrer">
                    @else
                        <x-filament::icon icon="heroicon-o-building-storefront" class="h-10 w-10 shrink-0 text-gray-400" aria-hidden="true" />
                    @endif
                    <div class="min-w-0 flex-1">
                        <p class="greplio-item-title break-words">{{ $channel['name'] }}</p>
                        @if ($channel['address'])
                            <p class="greplio-supporting break-words">{{ $channel['address'] }}</p>
                        @endif
                    </div>
                    @if (in_array($channel['id'], $connectedChannelIds, true))
                        <p class="greplio-supporting">{{ __('Already connected') }}</p>
                    @else
                        <x-filament::button
                            wire:click="connectChannel({{ \Illuminate\Support\Js::from($channel['id']) }})"
                            wire:loading.attr="disabled"
                            wire:target="connectChannel"
                            class="min-h-11 w-full sm:w-auto"
                            aria-label="{{ __('Connect :business', ['business' => $channel['name']]) }}"
                        >
                            {{ __('Connect') }}
                        </x-filament::button>
                    @endif
                </li>
            @endforeach
        </ul>
    @elseif ($longList)
        <p role="status" class="greplio-supporting">
            {{ __('No businesses match that search. Try another business name or address.') }}
        </p>
    @endif
</div>

@error('selectedChannelId')
    <p id="google-business-channel-error" class="greplio-field-error" role="alert">{{ $message }}</p>
@enderror
