<x-filament-panels::page>
    @php($location = $this->location())

    <div class="greplio-focused-flow">
        @if ($location->isGoogleConnected())
            <div class="greplio-hero-icon">
                <x-filament::icon
                    icon="heroicon-o-check-circle"
                    class="greplio-action-icon h-8 w-8 sm:h-10 sm:w-10"
                    aria-hidden="true"
                />
            </div>

            <header class="space-y-3">
                <h1 class="greplio-page-title">{{ __('Google is connected') }}</h1>
                <p class="greplio-lead">
                    {{ __("I'm connected to this Google Business Profile and ready to help with the next step.") }}
                </p>
            </header>

            <dl class="divide-y divide-gray-200 border-y border-gray-200 py-2 dark:divide-white/10 dark:border-white/10">
                <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                    <dt class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Business') }}</dt>
                    <dd class="text-sm font-medium text-gray-950 dark:text-white">{{ $location->google_location_name ?: $location->name }}</dd>
                </div>

                @if ($location->google_location_address)
                    <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                        <dt class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Address') }}</dt>
                    <dd class="text-sm text-gray-700 dark:text-gray-300">{{ $location->formattedGoogleAddress() }}</dd>
                    </div>
                @endif

                <div class="grid gap-1 py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4">
                    <dt class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Connection') }}</dt>
                    <dd>
                        <x-filament::badge color="success" icon="heroicon-m-check-circle">
                            {{ __('Verified connection') }}
                        </x-filament::badge>
                    </dd>
                </div>
            </dl>

            @if ($this->canManageCurrentLocation())
                <div class="flex justify-end border-t border-gray-200 pt-4 dark:border-white/10">
                    <x-filament::dropdown placement="bottom-end">
                        <x-slot name="trigger">
                            <x-filament::button
                                color="gray"
                                icon="heroicon-o-ellipsis-horizontal"
                                :aria-label="__('Manage connection')"
                                class="min-h-11"
                            >
                                {{ __('Manage connection') }}
                            </x-filament::button>
                        </x-slot>

                        <x-filament::dropdown.list>
                            <x-filament::dropdown.list.item
                                color="danger"
                                icon="heroicon-o-link-slash"
                                wire:click="mountAction('disconnectGoogle')"
                            >
                                {{ __('Disconnect Google') }}
                            </x-filament::dropdown.list.item>
                        </x-filament::dropdown.list>
                    </x-filament::dropdown>
                </div>
            @endif
        @elseif ($this->isSelectionStep())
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

                <p class="greplio-supporting">{{ __('You can add more locations later.') }}</p>

            @else
                <div role="alert" class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                    {{ __('These Google businesses are already in Greplio. You can manage them from your locations.') }}
                </div>

            @endif

            <div class="border-t border-gray-200 pt-4 dark:border-white/10">
                <x-filament::button tag="a" :href="$this->dashboardUrl()" color="gray" class="min-h-11">
                    {{ __('Finish later') }}
                </x-filament::button>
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

            @unless ($this->canManageCurrentLocation())
                <div role="alert" class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                    {{ __('You can view this location, but a location manager needs to connect or change Google Business Profile.') }}
                </div>
            @endunless

            @if ($authorizationStarted && $this->canManageCurrentLocation())
                <div class="border-t border-gray-200 pt-4 dark:border-white/10">
                    <p class="greplio-supporting">{{ __('If you already approved access, I can check the Google connection again.') }}</p>
                    <x-filament::button
                        wire:click="checkConnection"
                        wire:loading.attr="disabled"
                        wire:target="checkConnection"
                        color="gray"
                        icon="heroicon-o-arrow-path"
                        class="mt-3 min-h-11"
                        aria-label="{{ __('Check Google again') }}"
                    >
                        <span wire:loading.remove wire:target="checkConnection">{{ __('Check Google again') }}</span>
                        <span wire:loading wire:target="checkConnection">{{ __("I'm checking your Google connection...") }}</span>
                    </x-filament::button>
                </div>
            @endif
        @endif

        <x-onboarding.action-bar>
            <div class="greplio-flow-actions">
                @if ($location->isGoogleConnected())
                    <x-filament::button tag="a" :href="$this->dashboardUrl()" icon="heroicon-o-map-pin" class="min-h-11 w-full sm:w-auto">
                        {{ __('Back to your locations') }}
                    </x-filament::button>

                    @if ($this->canManageCurrentLocation())
                        <x-filament::button
                            wire:click="connect"
                            wire:loading.attr="disabled"
                            wire:target="connect"
                            color="gray"
                            icon="heroicon-o-arrow-path"
                            class="min-h-11 w-full sm:w-auto"
                        >
                            {{ __('Reconnect Google') }}
                        </x-filament::button>
                    @endif
                @elseif ($this->isSelectionStep() && $this->hasSelectableChannels())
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
                @elseif ($this->canManageCurrentLocation())
                    <x-filament::button
                        wire:click="connect"
                        wire:loading.attr="disabled"
                        wire:target="connect"
                        :icon="$location->bundle_team_id ? 'heroicon-o-arrow-path' : 'heroicon-o-link'"
                        class="min-h-11 w-full sm:w-auto"
                        aria-label="{{ __('Connect Google') }}"
                    >
                        <span wire:loading.remove wire:target="connect">{{ __('Connect Google') }}</span>
                        <span wire:loading wire:target="connect">{{ __("I'm taking you to Google...") }}</span>
                    </x-filament::button>

                    <x-filament::button tag="a" :href="$this->dashboardUrl()" color="gray" class="min-h-11 w-full sm:w-auto">
                        {{ __('Finish later') }}
                    </x-filament::button>
                @else
                    <x-filament::button tag="a" :href="$this->dashboardUrl()" color="gray" class="min-h-11 w-full sm:w-auto">
                        {{ __('Back to your locations') }}
                    </x-filament::button>
                @endif
            </div>
        </x-onboarding.action-bar>
    </div>
</x-filament-panels::page>
