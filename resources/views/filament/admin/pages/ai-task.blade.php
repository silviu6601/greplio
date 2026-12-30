<x-filament-panels::page>
    @php($shown = $this->shown())
    @php($definition = $this->definition())
    @php($preview = $this->preview())
    @php($previewed = $this->previewed())
    @php($record = $this->operationRecord())
    @php($current = $this->previewId === null ? $preview : app(\App\Services\AiBrain\AiTaskConfigurationService::class)->preview($shown))

    <x-filament::section>
        <x-slot name="heading">{{ __('What runs now') }}</x-slot>
        <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
            @foreach ([
                __('Operation') => $definition['name'].' · '.$this->module.' · '.$this->task,
                __('Purpose') => $definition['purpose'],
                __('Greplio feature') => $this->feature()->name,
                __('Global default') => \App\Services\AiBrain\AiProviderPolicy::PROVIDER.' / '.\App\Services\AiBrain\AiProviderPolicy::MODEL,
                __('Runs on') => $current['provider'].' / '.$current['model'].' · '.($current['source'] === 'owner_exception' ? __('owner-approved exception') : __('standard')),
                __('State') => $current['blocked'] ? __('Blocked: private data may not go to this processor. Nothing is sent.') : __('Permitted'),
                __('Thinking mode') => $current['thinking'] === 'enabled' ? __('On') : __('Off'),
                __('Prompt version') => 'v'.$shown->version.' · '.$shown->status,
                __('Owner approval') => $this->approvalStatus($shown),
                __('Knowledge version') => ($knowledge = $this->feature()->activeKnowledgeVersion()) ? 'v'.$knowledge->version : __('none'),
                __('Input data') => $definition['context'],
                __('Runs when') => $definition['trigger'],
                __('Code') => $definition['entry'],
                __('Output limit') => $current['max_output_tokens'] ?? __('set by the code'),
                __('Reasoning effort') => $current['thinking'] === 'enabled' ? ($current['reasoning_effort'] ?? __('default')) : __('not used'),
                __('Variables') => implode(', ', (array) $shown->variables),
                __('Last success') => $record['success'] ? $record['success']->created_at.' · '.$record['success']->model.' · '.($record['success']->duration_ms ?? '—').' ms' : __('Never'),
                __('Last failure') => $record['failure'] ? $record['failure']->created_at.' · '.$record['failure']->error_category : __('None'),
                __('Tokens in / out (all runs)') => number_format($record['input_tokens']).' / '.number_format($record['output_tokens']),
                __('Recorded cost (all runs)') => '$'.number_format($record['cost'], 4),
            ] as $label => $value)
                <div class="min-w-0"><dt class="greplio-supporting">{{ $label }}</dt><dd class="break-words">{{ $value }}</dd></div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('Exact request of v:version, with invented input', ['version' => $previewed->version]) }}</x-slot>
        <x-slot name="description">{{ __('Protected rules are included. Every conditional rule is switched on. No customer data.') }}</x-slot>
        <p class="greplio-supporting mb-3">{{ __('This version proposes :route and thinking :thinking.', ['route' => $preview['proposed'], 'thinking' => $preview['thinking']]) }} {{ $preview['permitted'] ? '' : __('Not permitted without the owner’s approval; it would not run.') }}</p>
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
        <x-slot name="description">{{ $this->isOwner() ? __('You are the designated owner: approving, activating and rolling back are recorded with your reason.') : __('Only the designated owner can approve, activate or roll back a version.') }}</x-slot>
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($this->versions() as $version)
                @php($test = $this->testOf($version))
                <li class="py-3 text-sm">
                    <p><span class="font-semibold">v{{ $version->version }}</span> · {{ $version->status === 'active' && $version->id !== $shown->id ? __('older, not used') : $version->status }} · {{ data_get($version->model_settings, 'provider') ? data_get($version->model_settings, 'provider').' / '.data_get($version->model_settings, 'model') : __('standard model') }}</p>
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
                        @if ($version->status === 'draft' && $definition['status'] !== 'not_called')
                            @if ($this->isOwner() && ! app(\App\Services\AiBrain\AiTaskConfigurationService::class)->preview($version)['permitted'])
                                <x-filament::button size="xs" color="warning" wire:click="mountAction('approveRoute', { promptId: {{ $version->id }} })">{{ __('Approve this model') }}</x-filament::button>
                            @endif
                            <x-filament::button size="xs" color="gray" wire:click="mountAction('testVersion', { promptId: {{ $version->id }} })">{{ __('Test') }}</x-filament::button>
                            @if ($test?->passed && $this->isOwner())
                                <x-filament::button size="xs" wire:click="mountAction('approveVersion', { promptId: {{ $version->id }} })">{{ __('Approve') }}</x-filament::button>
                            @endif
                        @endif
                        @if ($this->isOwner() && in_array($version->status, ['approved', 'rolled_back']) && $version->approved_at)
                            <x-filament::button size="xs" wire:click="mountAction('activateVersion', { promptId: {{ $version->id }} })">{{ __('Activate') }}</x-filament::button>
                        @endif
                        @if ($this->isOwner() && $this->canRollBack($version))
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
