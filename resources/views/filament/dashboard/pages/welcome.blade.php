<x-filament-panels::page>
    @php($locations = $this->locations())
    @php($pendingOnboardings = $this->pendingOnboardings())
    @php($canCreateLocation = $this->canCreateLocation())
    @php($connectionSuccess = session('location_connection_success'))
    @php($connectionNotice = session('location_connection_notice'))

    @if (is_array($connectionSuccess))
        <div role="status" class="mb-6 rounded-lg bg-success-50 px-4 py-3 text-success-800 dark:bg-success-500/10 dark:text-success-200">
            <p class="font-semibold">{{ __(':location is connected.', ['location' => $connectionSuccess['name']]) }}</p>
            @if ($connectionSuccess['address'])
                <p class="mt-1 text-sm">{{ $connectionSuccess['address'] }}</p>
            @endif
        </div>
    @elseif ($connectionNotice)
        <div role="status" class="mb-6 rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-300">
            {{ $connectionNotice }}
        </div>
    @endif

    @if ($locations->isEmpty() && $pendingOnboardings->isEmpty())
        <div class="greplio-focused-flow">
            <div class="greplio-hero-icon">
                <x-filament::icon
                    icon="heroicon-o-map-pin"
                    class="greplio-action-icon h-8 w-8 sm:h-10 sm:w-10"
                    aria-hidden="true"
                />
            </div>

            <header class="space-y-3">
                <h1 class="greplio-page-title">{{ __('Welcome to Greplio!') }}</h1>
                <p class="greplio-lead">
                    {{ __("I'm your AI growth manager for Google Business Profile.") }}
                </p>
                <p class="greplio-body">
                    {{ __("I'll help you rank higher on Google, get more genuine reviews and grow your business while you focus on what you do best.") }}
                </p>
            </header>

            @if ($canCreateLocation)
                <div>
                    <x-filament::button
                        wire:click="addFirstLocation"
                        icon="heroicon-o-plus"
                        size="lg"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        {{ __('Add your first location') }}
                    </x-filament::button>
                </div>
            @else
                <p class="greplio-supporting">
                    {{ __('No locations have been assigned to you yet. Please ask a workspace administrator for access.') }}
                </p>
            @endif
        </div>
    @else
        <div class="greplio-locations-flow">
            <header class="space-y-3">
                <h1 class="greplio-page-title">{{ __('Your locations') }}</h1>
                <p class="greplio-lead">
                    {{ __("I'll keep your Google Business Profiles organized here.") }}
                </p>
            </header>

            @if ($pendingOnboardings->isNotEmpty())
                <section aria-labelledby="pending-setup-heading" class="space-y-3">
                    <div>
                        <h2 id="pending-setup-heading" class="greplio-section-title">{{ __('Setup in progress') }}</h2>
                        <p class="greplio-supporting mt-1">{{ __('I kept your place so you can continue when you are ready.') }}</p>
                    </div>

                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($pendingOnboardings as $onboarding)
                            <li wire:key="pending-onboarding-{{ $onboarding->getKey() }}" class="flex flex-col gap-4 py-4 sm:flex-row sm:items-center sm:justify-between">
                                <div class="flex min-w-0 items-start gap-3">
                                    <x-filament::icon icon="heroicon-o-arrow-path" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                                    <div>
                                        <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Google Business Profile setup') }}</p>
                                        <p class="greplio-supporting">{{ $onboarding->statusEnum()->label() }}</p>
                                    </div>
                                </div>

                                <div class="flex items-center gap-2 sm:justify-end">
                                    <x-filament::button
                                        wire:click="resumeOnboarding"
                                        icon="heroicon-o-arrow-right"
                                        class="min-h-11"
                                    >
                                        {{ __('Continue setup') }}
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
                                                wire:click="mountAction('cancelOnboarding', { onboardingId: {{ $onboarding->getKey() }} })"
                                            >
                                                {{ __('Cancel setup') }}
                                            </x-filament::dropdown.list.item>
                                        </x-filament::dropdown.list>
                                    </x-filament::dropdown>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section aria-labelledby="managed-locations-heading" class="space-y-3">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 id="managed-locations-heading" class="greplio-section-title">{{ __('Locations I manage') }}</h2>
                        <p class="greplio-supporting mt-1">{{ __("Here are the locations I'm managing for you.") }}</p>
                    </div>

                    @if ($canCreateLocation && $pendingOnboardings->isEmpty())
                        <x-filament::button
                            wire:click="addFirstLocation"
                            icon="heroicon-o-plus"
                            class="min-h-11 w-full sm:w-auto"
                        >
                            {{ __('Add location') }}
                        </x-filament::button>
                    @endif
                </div>

                @if ($locations->isEmpty())
                    <p class="greplio-supporting">{{ __('No locations have been added yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($locations as $location)
                            <li wire:key="location-{{ $location->getKey() }}" class="flex flex-col gap-4 py-4 sm:flex-row sm:items-center sm:justify-between">
                                <div class="flex min-w-0 items-start gap-3">
                                    <x-filament::icon icon="heroicon-o-map-pin" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                                    <div class="min-w-0">
                                        <p class="text-base font-semibold text-gray-950 dark:text-white">{{ $location->name }}</p>
                                        @if ($location->formattedGoogleAddress())
                                            <p class="greplio-supporting">{{ $location->formattedGoogleAddress() }}</p>
                                        @endif
                                        <div class="mt-2">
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
                                    </div>
                                </div>

                                @if ($this->canManageLocation($location) || $this->canManageAssignments() || $this->canRemoveLocation($location))
                                    <div class="flex items-center gap-2 sm:justify-end">
                                        @if ($this->canManageLocation($location) && ! $location->isGoogleConnected())
                                            <x-filament::button
                                                tag="a"
                                                color="gray"
                                                :icon="$location->bundle_team_id ? 'heroicon-o-arrow-path' : 'heroicon-o-link'"
                                                class="greplio-action-button min-h-11"
                                                :href="\App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                            >
                                                {{ $location->bundle_team_id ? __('Reconnect Google') : __('Connect Google') }}
                                            </x-filament::button>
                                        @endif

                                        @if ($this->canManageAssignments() || $this->canRemoveLocation($location) || ($this->canManageLocation($location) && $location->isGoogleConnected()))
                                            <x-filament::dropdown placement="bottom-end">
                                                <x-slot name="trigger">
                                                    <x-filament::button
                                                        color="gray"
                                                        icon="heroicon-o-ellipsis-horizontal"
                                                        :aria-label="__('Manage location :location', ['location' => $location->name])"
                                                        class="min-h-11"
                                                    >
                                                        {{ __('Manage location') }}
                                                    </x-filament::button>
                                                </x-slot>

                                                <x-filament::dropdown.list>
                                                    @if ($this->canManageAssignments())
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-user-group"
                                                            :href="\App\Filament\Dashboard\Pages\ManageLocationAccess::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Manage access') }}
                                                        </x-filament::dropdown.list.item>
                                                    @endif

                                                    @if ($this->canManageLocation($location) && $location->isGoogleConnected())
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-arrow-path"
                                                            :href="\App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Reconnect Google') }}
                                                        </x-filament::dropdown.list.item>

                                                        <x-filament::dropdown.list.item
                                                            color="danger"
                                                            icon="heroicon-o-link-slash"
                                                            wire:click="mountAction('disconnectGoogle', { locationId: {{ $location->getKey() }} })"
                                                        >
                                                            {{ __('Disconnect Google') }}
                                                        </x-filament::dropdown.list.item>
                                                    @endif

                                                    @if ($this->canRemoveLocation($location))
                                                        <x-filament::dropdown.list.item
                                                            color="danger"
                                                            icon="heroicon-o-trash"
                                                            wire:click="mountAction('removeLocation', { locationId: {{ $location->getKey() }} })"
                                                        >
                                                            {{ __('Remove location') }}
                                                        </x-filament::dropdown.list.item>
                                                    @endif
                                                </x-filament::dropdown.list>
                                            </x-filament::dropdown>
                                        @endif
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    @endif
</x-filament-panels::page>
