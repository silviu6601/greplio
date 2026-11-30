@props([
    'channels',
    'selectedChannelId' => '',
    'connectedChannelIds' => [],
    'longList' => false,
])

@if ($longList)
    <div class="space-y-4">
        <div>
            <label for="google-business-search" class="greplio-field-label">
                {{ __('Search businesses') }}
            </label>
            <x-filament::input.wrapper class="mt-2">
                <x-filament::input
                    id="google-business-search"
                    type="search"
                    wire:model.live.debounce.300ms="channelSearch"
                    placeholder="{{ __('Business name or address') }}"
                />
            </x-filament::input.wrapper>
        </div>

        <div>
        <label for="google-business-channel" class="greplio-field-label">
            {{ __('Google Business Profile') }}
        </label>
        <x-filament::input.wrapper class="mt-2">
            <x-filament::input.select
                id="google-business-channel"
                wire:model.live="selectedChannelId"
                aria-describedby="{{ $errors->has('selectedChannelId') ? 'google-business-channel-help google-business-channel-error' : 'google-business-channel-help' }}"
            >
                <option value="">{{ __('Select a business') }}</option>
                @foreach ($channels as $channel)
                    @php($alreadyConnected = in_array($channel['id'], $connectedChannelIds, true))
                    <option value="{{ $channel['id'] }}" @disabled($alreadyConnected)>
                        {{ $channel['name'] }}
                        @if ($channel['address'])
                            — {{ $channel['address'] }}
                        @endif
                        @if ($alreadyConnected)
                            — {{ __('Already added to Greplio') }}
                        @endif
                    </option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <p id="google-business-channel-help" class="greplio-field-help">
            {{ __('Choose the verified business name and address you want me to manage.') }}
        </p>
        @if ($channels === [])
            <p role="status" class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('No businesses match that search. Try another business name or address.') }}
            </p>
        @endif
        </div>
    </div>
@else
    <fieldset @if ($errors->has('selectedChannelId')) aria-describedby="google-business-channel-error" @endif>
        <legend class="greplio-field-label">
            {{ __('Google Business Profile') }}
        </legend>

        <div class="mt-2 divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($channels as $channel)
                @php($alreadyConnected = in_array($channel['id'], $connectedChannelIds, true))
                @php($optionId = 'google-business-channel-'.$channel['id'])

                <label
                    for="{{ $optionId }}"
                    @class([
                        'flex min-h-16 cursor-pointer items-start gap-3 px-4 py-3 transition',
                        'hover:bg-gray-50 dark:hover:bg-white/5' => ! $alreadyConnected,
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

                    <span class="min-w-0">
                        <span class="block text-sm font-semibold text-gray-950 dark:text-white">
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
@endif

@error('selectedChannelId')
    <p id="google-business-channel-error" class="greplio-field-error">{{ $message }}</p>
@enderror
