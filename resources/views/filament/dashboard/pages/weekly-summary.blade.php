<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
    @endphp

    <div class="greplio-focused-flow">
        @if (! $this->hasIntelligence())
            <header class="space-y-2">
                <p class="greplio-supporting">{{ $location->name }}</p>
                <h1 class="greplio-page-title">{{ __('Weekly summary') }}</h1>
                <p class="greplio-body">{{ __('One clear view of what I checked and what still needs you. A quiet week is a good week when nothing is broken.') }}</p>
            </header>
        @endif

        @if ($this->canManage($location))
            <div class="flex flex-wrap gap-3">
                <x-filament::button wire:click="runCycle" wire:loading.attr="disabled" icon="heroicon-o-arrow-path" class="min-h-11">{{ $this->hasIntelligence() ? __('Check my opportunities now') : __('Run this week’s summary') }}</x-filament::button>
                @if ($this->hasIntelligence())
                    <x-filament::button color="gray" wire:click="togglePause" class="min-h-11" :icon="$this->monitoringPaused() ? 'heroicon-o-play' : 'heroicon-o-pause'">{{ $this->monitoringPaused() ? __('Resume checks') : __('Pause checks') }}</x-filament::button>
                @endif
            </div>
        @endif

        @if ($this->hasIntelligence())
            @include('filament.dashboard.pages.partials.growth-intelligence', ['location' => $location])
            <h2 class="text-lg font-bold text-gray-950 dark:text-white">{{ __('Weekly summary') }}</h2>
        @endif

        @if ($this->cycles()->isEmpty())
            <p class="text-sm text-gray-500">{{ __('No weekly summary yet.') }}</p>
        @else
            @foreach ($this->cycles() as $cycle)
                <section wire:key="cycle-{{ $cycle->id }}" class="space-y-3 rounded-lg border border-gray-200 p-4 dark:border-white/10" aria-labelledby="cycle-{{ $cycle->id }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="cycle-{{ $cycle->id }}" class="font-bold text-gray-950 dark:text-white">{{ $cycle->finished_at?->isoFormat('LLL') }}</h2>
                        <x-filament::badge color="{{ $cycle->summary['quiet'] ? 'success' : 'warning' }}">{{ $cycle->summary['quiet'] ? __('All clear') : __('Needs attention') }}</x-filament::badge>
                    </div>

                    <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="font-semibold text-gray-500">{{ __('Reviews') }}</dt>
                            <dd class="mt-1 text-gray-700 dark:text-gray-300">{{ $cycle->summary['reviews']['unanswered'] }} {{ __('unanswered') }} / {{ $cycle->summary['reviews']['total_imported'] ?? 0 }}</dd>
                        </div>
                        <div>
                            <dt class="font-semibold text-gray-500">{{ __('Content topics') }}</dt>
                            <dd class="mt-1 text-gray-700 dark:text-gray-300">{{ $cycle->summary['content_topics'] }}</dd>
                        </div>
                        <div>
                            <dt class="font-semibold text-gray-500">{{ __('Completed actions') }}</dt>
                            <dd class="mt-1 text-gray-700 dark:text-gray-300">{{ $cycle->summary['completed_actions_this_week'] ?? 0 }}</dd>
                        </div>
                    </dl>

                    @if ($cycle->summary['attention'])
                        <ul class="list-inside list-disc text-sm text-gray-700 dark:text-gray-300">
                            @foreach ($cycle->summary['attention'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                    @elseif ($cycle->summary['quiet'])
                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Nothing needs your decision right now.') }}</p>
                    @else
                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Not enough current data to confirm the profile is healthy.') }}</p>
                    @endif

                    <p class="text-xs text-gray-500">
                        @if ($cycle->summary['period_start'] ?? null)
                            {{ __('Week of :from to :to', ['from' => \Illuminate\Support\Carbon::parse($cycle->summary['period_start'])->isoFormat('LL'), 'to' => \Illuminate\Support\Carbon::parse($cycle->summary['period_end'])->isoFormat('LL')]) }} ·
                        @endif
                        {{ __('Changes verified on Google') }}: {{ $cycle->summary['verified_external_this_week'] ?? 0 }}
                        · {{ __('Waiting for Google') }}: {{ $cycle->summary['submitted_pending_this_week'] ?? 0 }}
                        @if ($cycle->summary['verified_simulated_this_week'] ?? 0)
                            · {{ __('Verified in a test only') }}: {{ $cycle->summary['verified_simulated_this_week'] }}
                        @endif
                    </p>
                </section>
            @endforeach
        @endif
    </div>
</x-filament-panels::page>
