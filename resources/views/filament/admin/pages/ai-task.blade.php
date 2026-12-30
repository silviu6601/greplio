<x-filament-panels::page>
    @php($shown = $this->shown())
    @php($definition = $this->definition())
    @php($preview = $this->preview())
    @php($previewed = $this->previewed())
    @php($current = $this->previewId === null ? $preview : app(\App\Services\AiBrain\AiTaskConfigurationService::class)->preview($shown))

    <x-filament::section>
        <x-slot name="heading">{{ __('What runs now') }}</x-slot>
        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
            @foreach ([
                __('Operation') => $this->module.' · '.$this->task,
                __('Provider and model') => $current['provider'].' / '.$current['model'].' · '.($current['source'] === 'task' ? __('set on this task') : __('role default')),
                __('Prompt version') => 'v'.$shown->version.' · '.$shown->status,
                __('Knowledge version') => ($knowledge = $this->feature()->activeKnowledgeVersion()) ? 'v'.$knowledge->version : __('none'),
                __('Context') => $definition['context'],
                __('Runs when') => $definition['trigger'],
                __('Code') => $definition['entry'],
                __('Output limit') => $current['max_output_tokens'] ?? __('set by the code'),
                __('Reasoning effort') => $current['reasoning_effort'] ?? __('default'),
                __('Variables') => implode(', ', (array) $shown->variables),
            ] as $label => $value)
                <div class="min-w-0"><dt class="greplio-supporting">{{ $label }}</dt><dd class="break-words">{{ $value }}</dd></div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('Exact request of v:version, with invented input', ['version' => $previewed->version]) }}</x-slot>
        <x-slot name="description">{{ __('Protected rules are included. Every conditional rule is switched on. No customer data.') }}</x-slot>
        <p class="text-sm font-semibold">{{ __('Instructions') }}</p>
        <pre class="whitespace-pre-wrap break-words text-xs">{{ $preview['system'] }}</pre>
        <p class="mt-4 text-sm font-semibold">{{ __('Input') }}</p>
        <pre class="whitespace-pre-wrap break-words text-xs">{{ $preview['user'] }}</pre>
        @if ($preview['schema'])
            <p class="mt-4 text-sm font-semibold">{{ __('Output schema') }}</p>
            <p class="greplio-supporting">{{ __('For providers without native schema support it is appended to the instructions as “Return JSON matching this schema”.') }}</p>
            <pre class="whitespace-pre-wrap break-words text-xs">{{ json_encode($preview['schema'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        @endif
        <p class="mt-4 text-sm font-semibold">{{ __('Protected rules') }}</p>
        @forelse ($preview['guardrails'] as $rule)
            <p class="greplio-supporting">{{ $rule['when'] ? __('Only when').' '.$rule['when'] : __('Always') }}: {{ $rule['text'] }}</p>
        @empty
            <p class="greplio-supporting">{{ __('None: the wording above is everything.') }}</p>
        @endforelse
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Versions') }}</x-slot>
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($this->versions() as $version)
                @php($test = $this->testOf($version))
                <li class="py-3 text-sm">
                    <p><span class="font-semibold">v{{ $version->version }}</span> · {{ $version->status === 'active' && $version->id !== $shown->id ? __('older, not used') : $version->status }} · {{ data_get($version->model_settings, 'provider', __('role default')) }} {{ data_get($version->model_settings, 'model') }}</p>
                    @if ($test)
                        <p class="greplio-supporting">{{ __('Test') }} #{{ $test->id }}: {{ $test->summary }}</p>
                        <details>
                            <summary class="cursor-pointer">{{ __('Compare results') }}</summary>
                            @foreach (['candidate' => __('This version'), 'active' => __('Version in use at test time')] as $side => $label)
                                @if ($run = data_get($test->ai_results, $side))
                                    <p class="mt-2 font-semibold">{{ $label }}: v{{ $run['version'] }} · {{ $run['model'] }} · {{ $run['duration_ms'] }} ms · {{ $run['input_tokens'] }}/{{ $run['output_tokens'] }} {{ __('tokens') }} · ${{ number_format((float) $run['cost'], 5) }}</p>
                                    <pre class="whitespace-pre-wrap break-words text-xs">{{ $run['error'] ?? $run['output'] }}</pre>
                                @endif
                            @endforeach
                            <p class="mt-2 font-semibold">{{ __('Checks and judge') }}</p>
                            <pre class="whitespace-pre-wrap break-words text-xs">{{ json_encode(['checks' => $test->deterministic_results, 'judge' => data_get($test->ai_results, 'judge')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    @endif
                    <div class="mt-2 flex flex-wrap gap-2">
                        <x-filament::button size="xs" color="gray" wire:click="$set('previewId', {{ $version->id }})">{{ __('Preview') }}</x-filament::button>
                        @if (in_array($version->status, ['draft']) && $definition['status'] !== 'not_called')
                            <x-filament::button size="xs" color="gray" wire:click="mountAction('testVersion', { promptId: {{ $version->id }} })">{{ __('Test') }}</x-filament::button>
                            @if ($test?->passed)
                                <x-filament::button size="xs" wire:click="approve({{ $version->id }})">{{ __('Approve') }}</x-filament::button>
                            @endif
                        @endif
                        @if (in_array($version->status, ['approved', 'rolled_back']) && $version->approved_at)
                            <x-filament::button size="xs" wire:click="mountAction('activateVersion', { promptId: {{ $version->id }} })">{{ __('Activate') }}</x-filament::button>
                        @endif
                        @if ($this->canRollBack($version))
                            <x-filament::button size="xs" color="danger" wire:click="mountAction('rollbackVersion', { promptId: {{ $version->id }} })">{{ __('Roll back') }}</x-filament::button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </x-filament::section>

    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('Latest executions') }}</x-slot>
        @include('filament.admin.pages.partials.ai-executions', ['executions' => $this->executions()])
    </x-filament::section>
</x-filament-panels::page>
