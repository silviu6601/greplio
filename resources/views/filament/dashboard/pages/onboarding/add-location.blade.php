<x-filament-panels::page>
    <div class="greplio-focused-flow">
        @if ($this->isSelectionStep())
            <header class="space-y-3">
                <p class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Step 2 of 2') }}</p>
                <h1 class="greplio-page-title">{{ __('Which business should I manage?') }}</h1>
                <p class="greplio-lead">
                    {{ __('Select the Google Business Profile you want me to help grow.') }}
                </p>
            </header>

            @if ($inlineError)
                <div role="alert" class="rounded-lg bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                    {{ $inlineError }}
                </div>
            @elseif ($inlineNotice)
                <div role="status" class="rounded-lg bg-success-50 px-4 py-3 text-sm text-success-700 dark:bg-success-500/10 dark:text-success-300">
                    {{ $inlineNotice }}
                </div>
            @endif

            @if ($this->hasSelectableChannels())
                <x-onboarding.google-location-choices
                    :channels="$this->filteredChannels()"
                    :selected-channel-id="$selectedChannelId"
                    :connected-channel-ids="$connectedChannelIds"
                    :long-list="$this->usesLongChannelList()"
                />

                <p class="greplio-supporting">
                    {{ __('You can add more locations later.') }}
                </p>

            @else
                <div role="alert" class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                    {{ __('These Google businesses are already in Greplio. You can manage them from your locations.') }}
                </div>

            @endif

            <div class="flex items-center justify-between gap-4 border-t border-gray-200 pt-4 dark:border-white/10">
                <x-filament::button tag="a" :href="$this->dashboardUrl()" color="gray" class="min-h-11">
                    {{ __('Finish later') }}
                </x-filament::button>

                <x-filament::dropdown placement="bottom-end">
                    <x-slot name="trigger">
                        <x-filament::button
                            color="gray"
                            icon="heroicon-o-ellipsis-horizontal"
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
        @else
            <header class="space-y-3">
                <p class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Step 1 of 2') }}</p>
                <h1 class="greplio-page-title">{{ __('Connect your Google Business Profile') }}</h1>
                <p class="greplio-lead">
                    {{ __("I'll connect to Google so I can get to know your business.") }}
                </p>
            </header>

            @if ($inlineError)
                <div role="alert" class="rounded-lg bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                    {{ $inlineError }}
                </div>
            @endif

            <div class="space-y-3">
                <h2 class="greplio-section-title">{{ __('What happens next') }}</h2>
                <ol class="list-decimal space-y-2 pl-5 text-sm leading-6 text-gray-700 dark:text-gray-300">
                    <li>{{ __('Sign in with the Google account you use to manage your business.') }}</li>
                    <li>{{ __('Allow access to your Google Business Profile.') }}</li>
                    <li>{{ __('Choose the business location you want me to manage.') }}</li>
                </ol>
            </div>

            <p class="greplio-supporting">
                {{ __('Google handles your sign-in. Greplio never receives your Google password, and you can disconnect later.') }}
            </p>

            @unless ($providerConfigured)
                <div role="alert" class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                    {{ __('Google connection is not available yet. Please ask your Greplio administrator to finish the provider setup.') }}
                </div>
            @endunless

            @if ($authorizationStarted && $inlineError)
                <div class="border-t border-gray-200 pt-4 dark:border-white/10">
                    <x-filament::button
                        wire:click="checkConnection"
                        wire:loading.attr="disabled"
                        wire:target="checkConnection"
                        color="gray"
                        icon="heroicon-o-arrow-path"
                        class="min-h-11"
                        aria-label="{{ __('Check Google again') }}"
                    >
                        <span wire:loading.remove wire:target="checkConnection">{{ __('Check Google again') }}</span>
                        <span wire:loading wire:target="checkConnection">{{ __("I'm checking your Google connection...") }}</span>
                    </x-filament::button>
                </div>
            @endif

            <div class="flex items-center justify-between gap-4 border-t border-gray-200 pt-4 dark:border-white/10">
                <p class="greplio-supporting">
                    {{ __('Finish later keeps this setup so you can continue when you are ready.') }}
                </p>

                <x-filament::dropdown placement="bottom-end">
                    <x-slot name="trigger">
                        <x-filament::button
                            color="gray"
                            icon="heroicon-o-ellipsis-horizontal"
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

        <x-onboarding.action-bar>
            <div class="greplio-flow-actions">
                @if ($this->isSelectionStep() && $this->hasSelectableChannels())
                    <x-filament::button
                        wire:click="addSelectedLocation"
                        wire:loading.attr="disabled"
                        wire:target="addSelectedLocation"
                        :disabled="blank($selectedChannelId)"
                        icon="heroicon-o-check"
                        class="min-h-11 w-full sm:w-auto"
                        aria-label="{{ __('Add selected location') }}"
                    >
                        <span wire:loading.remove wire:target="addSelectedLocation">{{ __('Add selected location') }}</span>
                        <span wire:loading wire:target="addSelectedLocation">{{ __("I'm connecting your selected location...") }}</span>
                    </x-filament::button>

                    <x-filament::button
                        wire:click="useDifferentGoogleAccount"
                        wire:loading.attr="disabled"
                        wire:target="useDifferentGoogleAccount"
                        color="gray"
                        icon="heroicon-o-arrow-path"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        {{ __('Use a different Google account') }}
                    </x-filament::button>
                @elseif ($this->isSelectionStep())
                    <x-filament::button tag="a" :href="$this->dashboardUrl()" icon="heroicon-o-map-pin" class="min-h-11 w-full sm:w-auto">
                        {{ __('Go to your locations') }}
                    </x-filament::button>

                    <x-filament::button
                        wire:click="useDifferentGoogleAccount"
                        wire:loading.attr="disabled"
                        wire:target="useDifferentGoogleAccount"
                        color="gray"
                        icon="heroicon-o-arrow-path"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        {{ __('Use a different Google account') }}
                    </x-filament::button>
                @else
                    <x-filament::button
                        wire:click="connect"
                        wire:loading.attr="disabled"
                        wire:target="connect"
                        icon="heroicon-o-link"
                        class="min-h-11 w-full sm:w-auto"
                        aria-label="{{ __('Connect Google') }}"
                    >
                        <span wire:loading.remove wire:target="connect">{{ __('Connect Google') }}</span>
                        <span wire:loading wire:target="connect">{{ __("I'm taking you to Google...") }}</span>
                    </x-filament::button>

                    <x-filament::button tag="a" :href="$this->dashboardUrl()" color="gray" class="min-h-11 w-full sm:w-auto">
                        {{ __('Finish later') }}
                    </x-filament::button>
                @endif
            </div>
        </x-onboarding.action-bar>
    </div>
</x-filament-panels::page>
