@props([
    'channels',
    'selectedChannelId' => '',
    'connectedChannelIds' => [],
    'longList' => false,
])

@php
    $selectableChannels = array_values(array_filter(
        $channels,
        static fn (array $channel): bool => ! in_array($channel['id'], $connectedChannelIds, true),
    ));
    $singleChannel = count($selectableChannels) === 1 ? $selectableChannels[0] : null;
@endphp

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

    @if ($singleChannel)
        <div class="border-y border-gray-200 py-3 dark:border-white/10">
            <p class="text-lg font-bold text-gray-950 dark:text-white">{{ $singleChannel['name'] }}</p>
            @if ($singleChannel['address'])
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $singleChannel['address'] }}</p>
            @endif
        </div>
    @elseif ($selectableChannels !== [])
        <fieldset @if ($errors->has('selectedChannelId')) aria-describedby="google-business-channel-error" @endif>
            <legend class="greplio-field-label">{{ __('Google Business Profiles') }}</legend>

            <div class="mt-1 divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                @foreach ($channels as $channel)
                    @php($alreadyConnected = in_array($channel['id'], $connectedChannelIds, true))
                    @php($optionId = 'google-business-channel-'.$channel['id'])

                    <label
                        for="{{ $optionId }}"
                        wire:key="google-business-option-{{ $channel['id'] }}"
                        @class([
                            'flex min-h-14 w-full cursor-pointer items-start gap-3 px-3 py-2.5 transition',
                            'hover:bg-gray-50 focus-within:bg-gray-50 dark:hover:bg-white/5 dark:focus-within:bg-white/5' => ! $alreadyConnected,
                            'cursor-not-allowed opacity-60' => $alreadyConnected,
                        ])
                    >
                        <x-filament::input.radio
                            id="{{ $optionId }}"
                            name="selectedChannelId"
                            value="{{ $channel['id'] }}"
                            wire:model.live="selectedChannelId"
                            :disabled="$alreadyConnected"
                            class="mt-1"
                        />

                        <span class="min-w-0 flex-1">
                            <span class="block text-lg font-bold text-gray-950 dark:text-white">
                                {{ $channel['name'] }}
                            </span>
                            @if ($channel['address'])
                                <span class="mt-1 block text-sm text-gray-600 dark:text-gray-300">
                                    {{ $channel['address'] }}
                                </span>
                            @endif
                            @if ($alreadyConnected)
                                <span class="mt-1 block text-sm font-medium text-primary-700 dark:text-primary-300">
                                    {{ __('Already added to Greplio') }}
                                </span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @else
        <div role="status" class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
            {{ __('These Google businesses are already in Greplio. You can manage them from your locations.') }}
        </div>
    @endif

    @if ($longList && $channels === [])
        <p role="status" class="text-sm text-gray-600 dark:text-gray-300">
            {{ __('No businesses match that search. Try another business name or address.') }}
        </p>
    @endif
</div>

@error('selectedChannelId')
    <p id="google-business-channel-error" class="greplio-field-error">{{ $message }}</p>
@enderror
