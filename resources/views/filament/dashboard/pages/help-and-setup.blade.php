@php use App\Filament\Dashboard\Pages\HelpAndSetup; @endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section
            :heading="__('Getting started')"
            :description="__('A step-by-step guide to add locations, connect Google and start monitoring.')"
        >
            <x-filament::button tag="a" :href="HelpAndSetup::setupGuideUrl()" color="gray" size="sm">
                {{ __('Open setup guide') }}
            </x-filament::button>
        </x-filament::section>

        <x-filament::section
            :heading="__('How Greplio works')"
            :description="__('What Greplio monitors, what it prepares, and what always needs your approval.')"
        >
            <x-filament::button tag="a" :href="HelpAndSetup::documentationUrl()" color="gray" size="sm">
                {{ __('Open product guide') }}
            </x-filament::button>
        </x-filament::section>

        @if ($this->showDemo())
            <x-filament::section
                :heading="__('Explore the demo')"
                :description="__('See Greplio on a sample business with sample data.')"
            >
                <x-filament::button tag="a" :href="HelpAndSetup::demoUrl()" color="gray" size="sm">
                    {{ __('Open the demo') }}
                </x-filament::button>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
