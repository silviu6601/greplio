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
            class="mb-4 flex items-start justify-between gap-3 greplio-card text-sm text-gray-700 dark:text-gray-300"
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
                <h1 class="greplio-page-title">{{ __('Businesses & Locations') }}</h1>

                @if ($canCreateLocation)
                    @php($addAction = $pendingOnboardings->isEmpty() ? 'connectGoogleBusiness' : 'resumeOnboarding')
                    <x-filament::button
                        wire:click="{{ $addAction }}"
                        wire:loading.attr="disabled"
                        wire:target="{{ $addAction }}"
                        icon="heroicon-o-plus"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        <span wire:loading.remove wire:target="{{ $addAction }}">{{ __('Add business') }}</span>
                        <span wire:loading wire:target="{{ $addAction }}">{{ __('One moment...') }}</span>
                    </x-filament::button>
                @endif
            </header>

            @if ($pendingOnboardings->isNotEmpty())
                <section aria-labelledby="pending-setup-heading" class="greplio-card space-y-3">
                    <div>
                        <h2 id="pending-setup-heading" class="greplio-section-title">{{ __('Setup in progress') }}</h2>
                    </div>

                    <ul class="divide-y divide-gray-200 dark:divide-white/10">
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
                    <p class="greplio-card greplio-supporting">{{ __('No locations have been added yet.') }}</p>
                    {{-- The table normally provides the dialogs; without it "Cancel setup" needs its own. --}}
                    <x-filament-actions::modals />
                @else
                    {{ $this->table }}
                @endif
            </section>
        </div>
    @endif
</x-filament-panels::page>
