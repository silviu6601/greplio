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
            <x-filament::badge color="gray">{{ __('Estimated research cost') }}: ${{ number_format($this->totalResearchCost(), 4) }}</x-filament::badge>
        </div>

        <div class="mt-4 divide-y divide-gray-200 dark:divide-white/10">
            @forelse ($features as $feature)
                <div class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold text-gray-950 dark:text-white">{{ $feature->name }}</span>
                            <x-filament::badge :color="$feature->implementation_status === 'deferred' ? 'warning' : ($feature->implementation_status === 'active' ? 'success' : 'gray')">
                                {{ __('Implementation') }}: {{ ucfirst($feature->implementation_status) }}
                            </x-filament::badge>
                            <x-filament::badge color="gray">
                                {{ __('Research') }}: {{ ucfirst($feature->research_status) }}
                            </x-filament::badge>
                        </div>
                        <p class="greplio-body mt-1">{{ $feature->description }}</p>
                        <p class="greplio-supporting mt-1">
                            {{ __('Schedule') }}: {{ ucfirst($feature->research_schedule) }}
                            · {{ $feature->prompts_count }} {{ __('prompt(s)') }}
                            · {{ $feature->research_runs_count }} {{ __('research run(s)') }}
                            · {{ $feature->proposals_count }} {{ __('proposal(s)') }}
                            · {{ __('Estimated cost') }} ${{ number_format((float) $feature->research_cost_total, 4) }}
                        </p>
                    </div>
                    <x-filament::button
                        tag="a"
                        :href="\App\Filament\Admin\Pages\AiBrainModule::getUrl(['feature' => $feature->key], true, 'admin')"
                        color="gray"
                        icon="heroicon-o-arrow-right"
                    >
                        {{ __('Open module') }}
                    </x-filament::button>
                </div>
            @empty
                <p class="greplio-supporting py-3">
                    {{ __('The feature registry has not been seeded yet.') }}
                </p>
            @endforelse
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Prompt transparency') }}</x-slot>
        <x-slot name="description">
            {{ __('Application-owned research, synthesis, generation and evaluation prompts are versioned and inspectable. Production changes require evaluation and explicit admin approval.') }}
        </x-slot>

        <p class="greplio-body mt-3">
            {{ __('Open a module to inspect its research evidence, approved knowledge, prompt versions, evaluations, costs, activation history and rollback controls.') }}
        </p>
    </x-filament::section>

    @php($model = $this->modelConfiguration())
    <x-filament::section>
        <x-slot name="heading">{{ __('Model configuration') }}</x-slot>
        <x-slot name="description">
            {{ __('Active default providers and models. Each feature can override these through its own prompt model settings.') }}
        </x-slot>

        <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
                <dt class="greplio-supporting">{{ __('Generation model') }}</dt>
                <dd class="greplio-body font-medium">{{ $model['generation_provider'] }} / {{ $model['generation_model'] }}</dd>
            </div>
            <div>
                <dt class="greplio-supporting">{{ __('Research model') }}</dt>
                <dd class="greplio-body font-medium">{{ $model['research_provider'] }} / {{ $model['research_model'] }}</dd>
            </div>
            <div>
                <dt class="greplio-supporting">{{ __('DeepSeek thinking (default)') }}</dt>
                <dd class="greplio-body font-medium">{{ $model['deepseek_thinking_default'] ? __('Enabled') : __('Disabled') }}</dd>
            </div>
            <div>
                <dt class="greplio-supporting">{{ __('DeepSeek pricing version') }}</dt>
                <dd class="greplio-body font-medium">{{ $model['deepseek_pricing_version'] ?: __('Unknown') }}</dd>
            </div>
            <div>
                <dt class="greplio-supporting">{{ __('Keyword portfolio cache') }}</dt>
                <dd class="greplio-body font-medium">{{ $model['keyword_cache_enabled'] ? __('Enabled').' · '.$model['keyword_cache_ttl_seconds'].'s' : __('Disabled') }}</dd>
            </div>
        </dl>
    </x-filament::section>
</x-filament-panels::page>
