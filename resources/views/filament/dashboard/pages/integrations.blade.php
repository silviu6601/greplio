@php
    use App\Filament\Dashboard\Pages\Integrations;
    use App\Filament\Dashboard\Resources\Locations\LocationResource;
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section
            :heading="__('Customer data sources')"
            :description="__('Systems that send Greplio legitimate customer or visit data for follow-up.')"
        >
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ trans_choice(':count connection|:count connections', $this->customerDataSourceCount(), ['count' => $this->customerDataSourceCount()]) }}
            </p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Create a connection and map its external location keys to your Greplio locations.') }}
            </p>
            <div class="mt-3">
                <x-filament::button tag="a" :href="Integrations::customerDataSourcesUrl()" color="gray" size="sm">
                    {{ __('Open customer data sources') }}
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section
            :heading="__('Review sources')"
            :description="__('Extra review platforms mapped to your locations. Google stays the primary channel.')"
        >
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ trans_choice(':count review source|:count review sources', $this->reviewSourceCount(), ['count' => $this->reviewSourceCount()]) }}
            </p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Each source is mapped to a location with its external profile ID and URL.') }}
            </p>
            <div class="mt-3">
                <x-filament::button tag="a" :href="Integrations::reviewSourcesUrl()" color="gray" size="sm">
                    {{ __('Open review sources') }}
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section
            :heading="__('Google connection lives with your locations')"
            :description="__('Connecting Google is per location, because each location has its own Google Business Profile.')"
        >
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('Open a location to see or fix its Google connection and monitoring state.') }}
            </p>
            <div class="mt-3">
                <x-filament::button
                    tag="a"
                    :href="LocationResource::getUrl('index', [], true, 'dashboard', tenant: \Filament\Facades\Filament::getTenant())"
                    color="gray"
                    size="sm"
                >
                    {{ __('Open locations') }}
                </x-filament::button>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
