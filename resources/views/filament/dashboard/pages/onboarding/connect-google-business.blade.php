<x-filament-panels::page>
    @php($location = $this->location())

    <div class="greplio-page-stack">
        <x-filament::section>
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="greplio-section-title">{{ $location->name }}</h2>
                <x-filament::badge :color="$location->isGoogleConnected() ? 'success' : 'gray'">
                    {{ $this->statusLabel($location) }}
                </x-filament::badge>
            </div>

            <p class="greplio-body mt-3">
                {{ __("I'll use Google to find this business and keep your profile details accurate.") }}
            </p>

            @if ($location->isGoogleConnected())
                <p class="greplio-success-note">
                    {{ __('I am managing :location on Google.', ['location' => $location->google_location_name ?: $location->name]) }}
                </p>

                <div class="mt-6">
                    <x-filament::button tag="a" class="min-h-11" :href="$this->dashboardUrl()">
                        {{ __('Back to my dashboard') }}
                    </x-filament::button>
                </div>
            @else
                <div class="greplio-inline-actions mt-6">
                    <x-filament::button wire:click="connect" icon="heroicon-o-link" class="min-h-11">
                        {{ __('Connect Google Business Profile') }}
                    </x-filament::button>
                    <x-filament::button wire:click="checkConnection" color="gray" class="min-h-11">
                        {{ __("I've finished signing in") }}
                    </x-filament::button>
                </div>

                <div class="greplio-secondary-actions">
                    <x-filament::button tag="a" color="gray" class="min-h-11" :href="$this->dashboardUrl()">
                        {{ __('Not now') }}
                    </x-filament::button>
                </div>
            @endif
        </x-filament::section>

        @if ($channels !== [] && ! $location->isGoogleConnected())
            <x-filament::section>
                <x-slot name="heading">{{ __('Which location should I manage?') }}</x-slot>
                <x-slot name="description">
                    {{ __('I found these businesses on Google. Choose the one that matches this location.') }}
                </x-slot>

                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($channels as $channel)
                        <li class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p class="font-medium text-gray-950 dark:text-white">{{ $channel['name'] }}</p>
                                @if ($channel['address'])
                                    <p class="greplio-supporting mt-1">{{ $channel['address'] }}</p>
                                @endif
                            </div>
                            <x-filament::button
                                size="sm"
                                class="min-h-11"
                                wire:click="chooseLocation('{{ $channel['id'] }}')"
                            >
                                {{ __('Use this location') }}
                            </x-filament::button>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
