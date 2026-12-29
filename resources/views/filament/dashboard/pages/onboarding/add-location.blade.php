<x-filament-panels::page>
    <div @class([
        'greplio-focused-flow',
        'greplio-business-selection-flow' => $this->isSelectionStep(),
    ])>
        @if ($this->isSelectionStep())
            <header class="space-y-2">
                <h1 class="greplio-page-title">{{ __('Choose your business') }}</h1>
                <p class="greplio-selection-copy">{{ __('Select the business you want Greplio to manage.') }}</p>
            </header>

            @if ($inlineError)
                <div role="alert" class="rounded-lg bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                    {{ $inlineError }}
                </div>
            @endif

            <x-onboarding.google-location-choices
                :channels="$this->filteredChannels()"
                :connected-channel-ids="$connectedChannelIds"
                :long-list="$this->usesLongChannelList()"
            />

            <x-filament::link tag="button" type="button" wire:click="useDifferentGoogleAccount" class="min-h-11">{{ __('Use another Google account') }}</x-filament::link>
            <p class="greplio-supporting">{{ __('You can connect additional locations later.') }}</p>
            <x-filament::link :href="$this->dashboardUrl()" color="gray" class="min-h-11 content-center">{{ __('Back') }}</x-filament::link>
        @elseif ($noBusinesses)
            <section class="greplio-card space-y-3">
                <h1 class="greplio-page-title">{{ __("We couldn't find an available business profile.") }}</h1>
                <p class="greplio-body">{{ __('Use the Google account through which you manage your business.') }}</p>
                @if ($inlineError)
                    <p role="alert" class="greplio-field-error">{{ $inlineError }}</p>
                @endif
                <div class="greplio-flow-actions">
                    <x-filament::button wire:click="useDifferentGoogleAccount" wire:loading.attr="disabled" icon="heroicon-o-link" class="min-h-11 w-full sm:w-auto">{{ __('Use another Google account') }}</x-filament::button>
                    <x-filament::button wire:click="refreshBusinesses" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-path" class="min-h-11 w-full sm:w-auto">{{ __('Refresh available businesses') }}</x-filament::button>
                    <x-filament::button wire:click="mountAction('cancelOnboarding')" color="gray" icon="heroicon-o-x-mark" class="min-h-11 w-full sm:w-auto">{{ __('Cancel') }}</x-filament::button>
                </div>
            </section>
        @else
            <header class="space-y-3">
                <h1 class="greplio-page-title">{{ __('Connect Google Business Profile') }}</h1>
                <p class="greplio-lead">
                    {{ __("Connect the Google account you use to manage your business. Then choose the location you'd like me to help grow.") }}
                </p>
                <p class="greplio-supporting">
                    {{ __("I use bundle.social to connect securely to Google. You'll see bundle.social during Google sign-in. I'll never see your Google password.") }}
                </p>
            </header>

            @if ($inlineError)
                <div role="alert" class="rounded-lg bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                    {{ $inlineError }}
                </div>
            @endif

            @unless ($providerConfigured)
                <div role="alert" class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                    {{ __('Google connection is not available yet. Please ask your Greplio administrator to finish the provider setup.') }}
                </div>
            @endunless

            <div class="flex justify-end">
                <x-filament::dropdown placement="bottom-end" shift teleport>
                    <x-slot name="trigger">
                        <x-filament::button
                            color="gray"
                            icon="heroicon-o-cog-6-tooth"
                            :aria-label="__('Manage setup')"
                            class="min-h-11"
                        >
                            {{ __('Manage setup') }}
                        </x-filament::button>
                    </x-slot>

                    <x-filament::dropdown.list>
                        <x-filament::dropdown.list.item
                            color="danger"
                            icon="heroicon-o-x-mark"
                            wire:click="mountAction('cancelOnboarding')"
                        >
                            {{ __('Cancel setup') }}
                        </x-filament::dropdown.list.item>
                    </x-filament::dropdown.list>
                </x-filament::dropdown>
            </div>
        @endif

        @unless ($this->isSelectionStep() || $noBusinesses)
            <x-onboarding.action-bar>
                <div class="greplio-flow-actions">
                    <x-filament::button
                        wire:click="connect"
                        wire:loading.attr="disabled"
                        wire:target="connect"
                        icon="heroicon-o-link"
                        class="min-h-11 w-full sm:w-auto"
                        aria-label="{{ __('Connect Google Business Profile') }}"
                    >
                        <span wire:loading.remove wire:target="connect">{{ __('Connect Google Business Profile') }}</span>
                        <span wire:loading wire:target="connect">{{ __("I'm taking you to Google...") }}</span>
                    </x-filament::button>

                    <x-filament::button tag="a" :href="$this->dashboardUrl()" color="gray" class="min-h-11 w-full sm:w-auto">
                        {{ __('Finish later') }}
                    </x-filament::button>
                </div>
            </x-onboarding.action-bar>
        @endunless
    </div>
</x-filament-panels::page>
