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

                @forelse ($scan->findings ?? [] as $finding)
                    @php($resolution = $this->resolutionFor($finding))
                    <article wire:key="guard-finding-{{ $loop->index }}" class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="font-bold">{{ $finding['title'] }}</h3>
                            <x-filament::badge color="gray">{{ $finding['severity'] }}</x-filament::badge>
                            @if ($resolution)
                                <x-filament::badge color="{{ $resolution['status'] === 'resolved' ? 'success' : 'warning' }}">{{ str_replace('_', ' ', ucfirst($resolution['status'])) }}</x-filament::badge>
                            @endif
                        </div>
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">
                            @foreach ((array) ($finding['evidence'] ?? []) as $evidence)
                                <li>{{ $evidence }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-sm font-medium">{{ __('Next review step') }}: {{ $finding['recommended_action'] }}</p>
                        @if ($finding['requires_customer_input'] ?? false)
                            <p class="mt-1 text-xs font-semibold text-amber-700 dark:text-amber-300">{{ __('This may need your confirmation.') }}</p>
                        @endif
                        @if ($this->canManageLocation($location) && $resolution === null)
                            <div class="mt-3 flex flex-wrap gap-2">
                                <x-filament::button wire:click="resolveFinding('{{ $finding['type'] }}')" color="success" size="sm" class="min-h-11">{{ __('Confirm / resolve') }}</x-filament::button>
                                <x-filament::button wire:click="snoozeFinding('{{ $finding['type'] }}')" color="gray" size="sm" class="min-h-11">{{ __('Snooze') }}</x-filament::button>
                                <x-filament::button wire:click="dismissFinding('{{ $finding['type'] }}')" color="gray" size="sm" class="min-h-11">{{ __('Dismiss') }}</x-filament::button>
                            </div>
                        @endif
                    </article>
                @empty
                    <p class="greplio-success-note">{{ __('No current policy or profile-integrity issue requires action.') }}</p>
                @endforelse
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
