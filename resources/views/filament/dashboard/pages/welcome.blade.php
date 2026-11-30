<x-filament-panels::page>
    @php($locations = $this->locations())
    @php($pendingOnboardings = $this->pendingOnboardings())
    @php($canCreateLocation = $this->canCreateLocation())

    @if ($locations->isEmpty() && $pendingOnboardings->isEmpty())
        <div class="greplio-onboarding-page">
            <div class="greplio-onboarding-card">
                <div class="greplio-hero-icon">
                    <x-filament::icon
                        icon="heroicon-o-map-pin"
                        class="greplio-action-icon h-8 w-8 sm:h-10 sm:w-10"
                        aria-hidden="true"
                    />
                </div>

                <h1 class="greplio-display-title">
                    {{ __('Welcome to Greplio!') }}
                </h1>

                <p class="greplio-lead">
                    {{ __("I'm your AI growth manager for Google Business Profile.") }}
                </p>

                <p class="greplio-body mx-auto mt-3 max-w-xl">
                    {{ __("I'll help you rank higher on Google, get more genuine reviews and grow your business while you focus on what you do best.") }}
                </p>

                @if ($canCreateLocation)
                    <div class="mt-8 sm:mt-10">
                        <x-filament::button
                            wire:click="addFirstLocation"
                            color="primary"
                            size="lg"
                            icon="heroicon-o-plus"
                            class="min-h-11 w-full sm:w-auto"
                        >
                            {{ __('Add your first location') }}
                        </x-filament::button>
                    </div>
                @else
                    <p class="greplio-supporting mt-8">
                        {{ __('No locations have been assigned to you yet. Please ask a workspace administrator for access.') }}
                    </p>
                @endif
            </div>
        </div>
    @else
        <h1 class="greplio-page-title">{{ __('Your locations') }}</h1>

        @if ($pendingOnboardings->isNotEmpty())
            <x-filament::section class="mt-6">
                <x-slot name="heading">{{ __('Finish adding a location') }}</x-slot>
                <x-slot name="description">{{ __('I kept your place so you can continue when you are ready.') }}</x-slot>

                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($pendingOnboardings as $onboarding)
                        <li wire:key="pending-onboarding-{{ $onboarding->getKey() }}" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex items-center gap-3">
                                <x-filament::icon icon="heroicon-o-arrow-path" class="greplio-action-icon h-5 w-5" aria-hidden="true" />
                                <div>
                                    <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Google Business Profile setup') }}</p>
                                    <p class="greplio-supporting">{{ $onboarding->statusEnum()->label() }}</p>
                                </div>
                            </div>
                            <div class="greplio-inline-actions">
                                <x-filament::button
                                    wire:click="resumeOnboarding"
                                    icon="heroicon-o-arrow-path"
                                    class="greplio-action-button min-h-11"
                                >
                                    {{ __('Continue setup') }}
                                </x-filament::button>
                                <x-filament::button
                                    wire:click="mountAction('cancelOnboarding', { onboardingId: {{ $onboarding->getKey() }} })"
                                    color="danger"
                                    icon="heroicon-o-x-mark"
                                    class="min-h-11"
                                >
                                    {{ __('Cancel setup') }}
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">{{ __('Locations I manage') }}</x-slot>
            <x-slot name="description">{{ __("Here are the locations I'm managing for you.") }}</x-slot>

            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($locations as $location)
                    <li wire:key="location-{{ $location->getKey() }}" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex items-center gap-3">
                            <x-filament::icon icon="heroicon-o-map-pin" class="greplio-action-icon h-5 w-5" aria-hidden="true" />
                            <div>
                                <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $location->name }}</span>
                                @if ($location->google_location_address)
                                    <p class="greplio-supporting">{{ $location->google_location_address }}</p>
                                @endif
                            </div>
                            <x-filament::badge
                                :color="$location->isGoogleConnected() ? 'success' : ($location->googleStatus()->value === 'error' ? 'danger' : 'gray')"
                                :icon="$location->isGoogleConnected() ? 'heroicon-m-check-circle' : ($location->googleStatus()->value === 'error' ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-arrow-path')"
                            >
                                @if ($location->isGoogleConnected())
                                    {{ __('Connected') }}
                                @elseif ($location->googleStatus()->value === 'connecting')
                                    {{ __('Setup in progress') }}
                                @elseif ($location->googleStatus()->value === 'error')
                                    {{ __('Needs attention') }}
                                @else
                                    {{ __('Not connected yet') }}
                                @endif
                            </x-filament::badge>
                        </div>
                        @if ($this->canManageLocation($location) || $this->canManageAssignments() || $this->canRemoveLocation($location))
                            <div class="flex flex-wrap gap-2">
                                @if ($this->canManageLocation($location))
                                    @if ($location->isGoogleConnected())
                                        <x-filament::button
                                            wire:click="mountAction('disconnectGoogle', { locationId: {{ $location->getKey() }} })"
                                            color="gray"
                                            icon="heroicon-o-link-slash"
                                            class="greplio-action-button min-h-11"
                                        >
                                            {{ __('Disconnect Google') }}
                                        </x-filament::button>
                                    @else
                                        <x-filament::button
                                            tag="a"
                                            color="gray"
                                            :icon="$location->bundle_team_id ? 'heroicon-o-arrow-path' : 'heroicon-o-link'"
                                            class="greplio-action-button min-h-11"
                                            :href="\App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                        >
                                            @if ($location->bundle_team_id)
                                                {{ __('Reconnect Google Business Profile') }}
                                            @else
                                                {{ __('Connect Google Business Profile') }}
                                            @endif
                                        </x-filament::button>
                                    @endif
                                @endif

                                @if ($this->canManageAssignments())
                                    <x-filament::button
                                        tag="a"
                                        color="gray"
                                        icon="heroicon-o-user-group"
                                        class="greplio-action-button min-h-11"
                                        :href="\App\Filament\Dashboard\Pages\ManageLocationAccess::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                    >
                                        {{ __('Manage access') }}
                                    </x-filament::button>
                                @endif

                                @if ($this->canRemoveLocation($location))
                                    <x-filament::button
                                        wire:click="mountAction('removeLocation', { locationId: {{ $location->getKey() }} })"
                                        color="danger"
                                        icon="heroicon-o-trash"
                                        class="min-h-11"
                                    >
                                        {{ __('Remove location') }}
                                    </x-filament::button>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($canCreateLocation)
                <div class="mt-6">
                    <x-filament::button
                        wire:click="addFirstLocation"
                        color="primary"
                        icon="heroicon-o-plus"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        {{ __('Add another location') }}
                    </x-filament::button>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
