<x-filament-panels::page>
    <div class="greplio-page-stack">
        <x-filament::section>
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="greplio-section-title">{{ __('Find your business on Google') }}</h2>
                <x-filament::badge color="gray">{{ $this->statusLabel() }}</x-filament::badge>
            </div>

            <p class="greplio-body mt-3">
                {{ __("Connect Google and I'll bring in the business name and address. You can then choose the correct location without typing those details again.") }}
            </p>

            @unless ($providerConfigured)
                <p class="greplio-supporting mt-3">
                    {{ __('Google connection is not configured yet. You can keep this setup for later while an administrator finishes it.') }}
                </p>
            @endunless

            @if ($channels === [])
                <div class="greplio-inline-actions mt-6">
                    <x-filament::button
                        wire:click="connect"
                        wire:loading.attr="disabled"
                        wire:target="connect"
                        icon="heroicon-o-link"
                        class="min-h-11"
                    >
                        {{ __('Connect Google Business Profile') }}
                    </x-filament::button>
                    <x-filament::button
                        wire:click="checkConnection"
                        wire:loading.attr="disabled"
                        wire:target="checkConnection"
                        color="gray"
                        class="min-h-11"
                    >
                        {{ __("I've finished signing in") }}
                    </x-filament::button>
                </div>
            @endif

            <div class="greplio-form-actions mt-6">
                <x-filament::button
                    wire:click="cancel"
                    wire:confirm="{{ __('Cancel this location setup? Any unfinished Google connection will be removed.') }}"
                    wire:loading.attr="disabled"
                    wire:target="cancel"
                    color="danger"
                    class="min-h-11"
                >
                    {{ __('Cancel setup') }}
                </x-filament::button>
                <x-filament::button tag="a" color="gray" class="min-h-11" :href="$this->dashboardUrl()">
                    {{ __('Not now') }}
                </x-filament::button>
            </div>
        </x-filament::section>

        @if ($channels !== [])
            <x-filament::section>
                <x-slot name="heading">{{ __('Which location should I manage?') }}</x-slot>
                <x-slot name="description">
                    {{ __('I found these businesses on Google. Choose the one that matches this location.') }}
                </x-slot>

                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($channels as $channel)
                        <li wire:key="onboarding-channel-{{ $channel['id'] }}" class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p class="font-medium text-gray-950 dark:text-white">{{ $channel['name'] }}</p>
                                @if ($channel['address'])
                                    <p class="greplio-supporting mt-1">{{ $channel['address'] }}</p>
                                @endif
                            </div>
                            <x-filament::button
                                wire:click="chooseLocation('{{ $channel['id'] }}')"
                                wire:loading.attr="disabled"
                                wire:target="chooseLocation('{{ $channel['id'] }}')"
                                class="min-h-11"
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
