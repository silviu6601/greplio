<x-filament-panels::page>
    @php($location = $this->location())

    <div class="greplio-focused-flow">
        <div class="greplio-hero-icon">
            <x-filament::icon
                icon="heroicon-o-check-circle"
                class="greplio-action-icon h-8 w-8 sm:h-10 sm:w-10"
                aria-hidden="true"
            />
        </div>

        <header class="space-y-3">
            <h1 class="greplio-page-title">{{ __("You're connected!") }}</h1>
            <p class="greplio-lead">
                {{ __("I've successfully connected your Google Business Profile.") }}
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
                    <dd class="text-sm text-gray-700 dark:text-gray-300">{{ $location->google_location_address }}</dd>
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

        <p class="greplio-body">
            {{ __("I've added this business to your locations. You can add more locations whenever you are ready.") }}
        </p>

        <div>
            <x-filament::button
                tag="a"
                :href="$this->dashboardUrl()"
                icon="heroicon-o-map-pin"
                class="min-h-11 w-full sm:w-auto"
            >
                {{ __('Go to your locations') }}
            </x-filament::button>
        </div>
    </div>
</x-filament-panels::page>
