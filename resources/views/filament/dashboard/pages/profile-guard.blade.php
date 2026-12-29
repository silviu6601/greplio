<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $scan = $this->latestScan();
    @endphp

    <div class="greplio-page">
        @if (in_array($scan?->status, ['queued', 'running'], true))
            <p role="status" class="greplio-supporting">{{ __("I'm running the read-only guard check now.") }}</p>
        @elseif ($scan?->status === 'failed')
            <div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                <p class="font-semibold">{{ __("I couldn't complete the latest guard check.") }}</p>
                <p class="mt-1">{{ $scan->error_message }}</p>
            </div>
        @elseif ($scan)
            <section class="space-y-4" aria-labelledby="guard-summary">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 id="guard-summary" class="greplio-section-title">{{ __('What I found') }}</h2>
                    <x-filament::badge :color="match($scan->risk_level) { 'high' => 'danger', 'medium' => 'warning', default => 'success' }">
                        {{ __('Risk') }}: {{ $scan->risk_level }}
                    </x-filament::badge>
                </div>
                <p class="text-gray-700 dark:text-gray-300">{{ $scan->summary }}</p>

                {{ $this->table }}
            </section>
        @elseif ($location->isGoogleConnected())
            <p class="greplio-supporting">{{ __("I'll show the guard findings here after the first check.") }}</p>
        @endif

        @if (! $location->isGoogleConnected())
            <p class="greplio-body" role="status">{{ __('Connect this business to Google so I can check its profile for changes and risks.') }}</p>
            @if ($this->canManageLocation($location))
                <x-filament::button tag="a" icon="heroicon-o-link" class="min-h-11" :href="\App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness::getUrl(['location' => $location->id])">{{ __('Connect Google') }}</x-filament::button>
            @endif
        @elseif ($this->canManageLocation($location))
            <x-filament::button wire:click="requestScan" wire:loading.attr="disabled" icon="heroicon-o-shield-check" class="min-h-11">
                {{ __('Check Profile Guard now') }}
            </x-filament::button>
        @endif
    </div>
</x-filament-panels::page>
