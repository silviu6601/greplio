<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ __('Connected location guard status') }}</x-slot>
        <x-slot name="description">{{ __('All checks are read-only. No Google profile change or automatic reversion is available.') }}</x-slot>

        <div class="space-y-3">
            @forelse ($this->locations() as $row)
                <article wire:key="profile-guard-location-{{ $row['location']->id }}" class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="font-bold">{{ $row['location']->name }}</h2>
                                <x-filament::badge color="gray">{{ str_replace('_', ' ', $row['state']?->profile_guard_status ?? 'idle') }}</x-filament::badge>
                                <x-filament::badge :color="match($row['scan']?->risk_level) { 'high' => 'danger', 'medium' => 'warning', 'low' => 'success', default => 'gray' }">
                                    {{ __('Risk') }}: {{ $row['scan']?->risk_level ?? 'unknown' }}
                                </x-filament::badge>
                            </div>
                            <p class="greplio-supporting mt-1">{{ $row['location']->tenant?->name }} · {{ $row['location']->formattedGoogleAddress() }}</p>
                            <p class="mt-2 text-sm">{{ $row['scan']?->summary ?? __('No guard scan yet.') }}</p>
                            <p class="greplio-supporting mt-2">{{ __('Last scan') }}: {{ $row['scan']?->finished_at?->toDateTimeString() ?? __('Never') }} · {{ __('Next') }}: {{ $row['state']?->next_profile_guard_at?->toDateTimeString() ?? __('Not scheduled') }}</p>
                        </div>
                        <x-filament::button wire:click="requestScan({{ $row['location']->id }})" size="sm">{{ __('Run read-only check') }}</x-filament::button>
                    </div>
                </article>
            @empty
                <p class="greplio-supporting">{{ __('No connected businesses are available.') }}</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
