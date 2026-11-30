<x-filament-panels::page>
    @php($features = $this->features())

    <x-filament::section>
        <x-slot name="heading">{{ __('Feature registry') }}</x-slot>
        <x-slot name="description">
            {{ __('Every customer-facing feature must have a registered intelligence module. Deterministic features keep standards and checks here without inserting an LLM into execution.') }}
        </x-slot>

        <div class="flex flex-wrap gap-2">
            <x-filament::badge color="gray">{{ __('Modules') }}: {{ count($features) }}</x-filament::badge>
            <x-filament::badge color="gray">{{ __('Prompts') }}: {{ $this->promptCount() }}</x-filament::badge>
            <x-filament::badge color="gray">{{ __('Active prompts') }}: {{ $this->activePromptCount() }}</x-filament::badge>
        </div>

        <div class="mt-4 divide-y divide-gray-200 dark:divide-white/10">
            @forelse ($features as $feature)
                <div class="py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium text-gray-950 dark:text-white">{{ $feature->name }}</span>
                        <x-filament::badge :color="$feature->status === 'deferred' ? 'warning' : 'gray'">
                            {{ ucfirst($feature->status) }}
                        </x-filament::badge>
                        <x-filament::badge color="gray">
                            {{ $feature->prompts_count }} {{ __('prompt(s)') }}
                        </x-filament::badge>
                    </div>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $feature->description }}</p>
                </div>
            @empty
                <p class="py-3 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('The feature registry has not been seeded yet.') }}
                </p>
            @endforelse
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Prompt transparency') }}</x-slot>
        <x-slot name="description">
            {{ __('Application-owned prompts are versioned here and must never be hidden in code. No production AI prompt is active in Phase 1.') }}
        </x-slot>

        @if ($this->promptCount() === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('No application-owned AI prompts exist yet.') }}
            </p>
        @endif

        <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
            {{ __('Research, evaluation, activation and rollback workflows arrive with the first AI-powered feature. This registry is the gate for that work.') }}
        </p>
    </x-filament::section>
</x-filament-panels::page>
