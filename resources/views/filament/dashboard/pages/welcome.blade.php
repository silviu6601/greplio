<x-filament-panels::page>
    @php($locations = $this->locations())
    @php($pendingOnboardings = $this->pendingOnboardings())
    @php($canCreateLocation = $this->canCreateLocation())
    @php($connectionSuccess = session('location_connection_success'))
    @php($connectionNotice = session('location_connection_notice'))

    @if (is_array($connectionSuccess))
        <div
            x-data="{ visible: true }"
            x-show="visible"
            role="status"
            class="mb-3 flex items-start justify-between gap-2 rounded-lg bg-success-50 px-3 py-1.5 text-success-800 dark:bg-success-500/10 dark:text-success-200"
        >
            <div>
                <p class="font-semibold">{{ __("I've connected your business!") }}</p>
                @if (filled($connectionSuccess['name'] ?? null))
                    <p class="mt-0.5 text-sm font-medium">{{ $connectionSuccess['name'] }}</p>
                @endif
            </div>
            <x-filament::icon-button
                color="gray"
                icon="heroicon-o-x-mark"
                :label="__('Dismiss connection confirmation')"
                x-on:click="visible = false"
            />
        </div>
    @elseif ($connectionNotice)
        <div
            x-data="{ visible: true }"
            x-show="visible"
            role="status"
            class="mb-4 flex items-start justify-between gap-3 rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-300"
        >
            <p>{{ $connectionNotice }}</p>
            <x-filament::icon-button
                color="gray"
                icon="heroicon-o-x-mark"
                :label="__('Dismiss status message')"
                x-on:click="visible = false"
            />
        </div>
    @endif

    @if ($connectionError)
        <div role="alert" class="mb-4 rounded-lg bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
            {{ $connectionError }}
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
                <p class="greplio-supporting">
                    {{ __('Connect the Google account you use to manage your business. I use bundle.social to connect securely to Google.') }}
                </p>
            </header>

            @if ($canCreateLocation)
                <div>
                    <x-filament::button
                        wire:click="connectGoogleBusiness"
                        wire:loading.attr="disabled"
                        wire:target="connectGoogleBusiness"
                        icon="heroicon-o-link"
                        size="lg"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        <span wire:loading.remove wire:target="connectGoogleBusiness">{{ __('Connect Google Business Profile') }}</span>
                        <span wire:loading wire:target="connectGoogleBusiness">{{ __("I'm taking you to Google...") }}</span>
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
            <header class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <h1 class="greplio-page-title">{{ __('Your locations') }}</h1>

                @if ($canCreateLocation && $pendingOnboardings->isEmpty())
                    <x-filament::button
                        wire:click="connectGoogleBusiness"
                        wire:loading.attr="disabled"
                        wire:target="connectGoogleBusiness"
                        icon="heroicon-o-plus"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        <span wire:loading.remove wire:target="connectGoogleBusiness">{{ __('Add location') }}</span>
                        <span wire:loading wire:target="connectGoogleBusiness">{{ __("I'm taking you to Google...") }}</span>
                    </x-filament::button>
                @endif
            </header>

            @if ($pendingOnboardings->isNotEmpty())
                <section aria-labelledby="pending-setup-heading" class="space-y-3">
                    <div>
                        <h2 id="pending-setup-heading" class="greplio-section-title">{{ __('Setup in progress') }}</h2>
                    </div>

                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($pendingOnboardings as $onboarding)
                            <li wire:key="pending-onboarding-{{ $onboarding->getKey() }}" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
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

            <section aria-label="{{ __('Your locations') }}" class="space-y-3">
                @if ($locations->isEmpty())
                    <p class="greplio-supporting">{{ __('No locations have been added yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($locations as $location)
                            @php($manager = $this->businessManagerSnapshot($location))
                            <li wire:key="location-{{ $location->getKey() }}" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="flex min-w-0 items-start gap-3">
                                    <x-filament::icon icon="heroicon-o-map-pin" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                                    <div class="min-w-0">
                                        <p class="text-lg font-bold text-gray-950 dark:text-white">{{ $location->name }}</p>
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
                                        @if (in_array($manager['state']?->assessment_status, ['queued', 'running'], true))
                                            <p class="greplio-supporting mt-2" role="status">
                                                {{ __("I'm getting to know your business and reviewing your Google Business Profile.") }}
                                            </p>
                                        @elseif ($manager['state']?->assessment_status === 'completed' && $manager['plan'])
                                            <div class="mt-2 space-y-1">
                                                <p class="text-sm text-gray-700 dark:text-gray-300">{{ $this->customerManagerMessage($manager['plan']) }}</p>
                                            </div>
                                        @elseif ($manager['state']?->assessment_status === 'failed')
                                            @if ($this->hasCompletedProfileAudit($location))
                                                <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                                                    {{ __("Your latest review is ready. Open your profile growth plan to see what I found.") }}
                                                </p>
                                                <x-filament::button
                                                    tag="a"
                                                    color="gray"
                                                    icon="heroicon-o-sparkles"
                                                    size="sm"
                                                    class="mt-2 min-h-11"
                                                    :href="\App\Filament\Dashboard\Pages\ProfileOptimization::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                >
                                                    {{ __('See my review') }}
                                                </x-filament::button>
                                            @else
                                                <p class="mt-2 text-sm text-danger-700 dark:text-danger-300">
                                                    {{ __("I couldn't finish my review yet.") }}
                                                </p>
                                                @if ($this->canManageLocation($location))
                                                    <x-filament::button
                                                        wire:click="retryBusinessAssessment({{ $location->getKey() }})"
                                                        color="gray"
                                                        icon="heroicon-o-arrow-path"
                                                        size="sm"
                                                        class="mt-2 min-h-11"
                                                    >
                                                        {{ __('Try my review again') }}
                                                    </x-filament::button>
                                                @endif
                                            @endif
                                        @endif
                                    </div>
                                </div>

                                @if ($this->canManageLocation($location) || $this->canManageAssignments() || $this->canRemoveLocation($location))
                                    <div class="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center sm:justify-end">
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

                                        @if (app(\App\Services\ContinuousIntelligence\ContinuousIntelligenceService::class)->sourceReport($location) !== null)
                                            <x-filament::button tag="a" icon="heroicon-o-sparkles" class="min-h-11 w-full sm:w-auto"
                                                :href="\App\Filament\Dashboard\Pages\WeeklySummary::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())">
                                                {{ __('AI Manager') }}
                                            </x-filament::button>
                                        @endif

                                        @if ($this->canManageAssignments() || $this->canRemoveLocation($location) || ($this->canManageLocation($location) && $location->isGoogleConnected()))
                                            <x-filament::dropdown placement="bottom-end" shift teleport>
                                                <x-slot name="trigger">
                                                    <x-filament::button
                                                        color="gray"
                                                        icon="heroicon-o-cog-6-tooth"
                                                        :aria-label="__('Manage location :location', ['location' => $location->name])"
                                                        class="min-h-11 w-full sm:w-auto"
                                                    >
                                                        <span class="inline-flex w-full items-center justify-between gap-2 sm:w-auto">
                                                            <span>{{ __('Manage location') }}</span>
                                                            <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4" aria-hidden="true" />
                                                        </span>
                                                    </x-filament::button>
                                                </x-slot>

                                                <x-filament::dropdown.list>
                                                    @if ($location->isGoogleConnected())
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-sparkles"
                                                            :href="\App\Filament\Dashboard\Pages\ProfileOptimization::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Profile growth plan') }}
                                                        </x-filament::dropdown.list.item>
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-shield-check"
                                                            :href="\App\Filament\Dashboard\Pages\ProfileGuard::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Profile Guard') }}
                                                        </x-filament::dropdown.list.item>
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-document-text"
                                                            :href="\App\Filament\Dashboard\Pages\ContentManager::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Content manager') }}
                                                        </x-filament::dropdown.list.item>
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-star"
                                                            :href="\App\Filament\Dashboard\Pages\ReviewCenter::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Review center') }}
                                                        </x-filament::dropdown.list.item>
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-qr-code"
                                                            :href="\App\Filament\Dashboard\Pages\ReviewGrowth::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Review growth') }}
                                                        </x-filament::dropdown.list.item>
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-calendar-days"
                                                            :href="\App\Filament\Dashboard\Pages\WeeklySummary::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Weekly summary') }}
                                                        </x-filament::dropdown.list.item>
                                                    @endif

                                                    @if ($this->canManageAssignments())
                                                        <x-filament::dropdown.list.item
                                                            tag="a"
                                                            icon="heroicon-o-user-group"
                                                            :href="\App\Filament\Dashboard\Pages\ManageLocationAccess::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                                                        >
                                                            {{ __('Manage access') }}
                                                        </x-filament::dropdown.list.item>
                                                    @endif
                                                </x-filament::dropdown.list>

                                                @if (($this->canManageLocation($location) && $location->isGoogleConnected()) || $this->canRemoveLocation($location))
                                                    <x-filament::dropdown.list>
                                                        @if ($this->canManageLocation($location) && $location->isGoogleConnected())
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
                                                @endif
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
