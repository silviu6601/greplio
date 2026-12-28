<x-filament-panels::page>
    @php($feature = $this->feature())
    @php($activeKnowledge = $feature->activeKnowledgeVersion())

    <div class="space-y-6">
        <x-filament::section>
            <x-slot name="heading">{{ __('Overview') }}</x-slot>
            <x-slot name="description">{{ $feature->description }}</x-slot>

            <div class="flex flex-wrap gap-2">
                <x-filament::badge color="gray">{{ __('Implementation') }}: {{ ucfirst($feature->implementation_status) }}</x-filament::badge>
                <x-filament::badge color="gray">{{ __('Research') }}: {{ ucfirst($feature->research_status) }}</x-filament::badge>
                <x-filament::badge color="gray">{{ __('Schedule') }}: {{ ucfirst($feature->research_schedule) }}</x-filament::badge>
                <x-filament::badge color="gray">{{ __('Evaluation') }}: {{ ucfirst($feature->evaluation_status) }}</x-filament::badge>
                <x-filament::badge color="gray">{{ __('Active knowledge') }}: {{ $activeKnowledge?->title ?? __('None') }}</x-filament::badge>
                <x-filament::badge color="gray">{{ __('Estimated cost') }}: ${{ number_format($this->totalCost(), 4) }}</x-filament::badge>
                @if ($feature->isKnowledgeStale())
                    <x-filament::badge color="warning" icon="heroicon-m-exclamation-triangle">{{ __('Knowledge due for refresh') }}</x-filament::badge>
                @endif
            </div>

            <div class="mt-4 grid gap-4 md:grid-cols-2">
                <div>
                    <h3 class="greplio-section-title">{{ __('Research objectives') }}</h3>
                    <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">
                        @foreach ((array) $feature->research_objectives as $objective)
                            <li>{{ $objective }}</li>
                        @endforeach
                    </ul>
                </div>
                <dl class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2 text-sm">
                    <dt class="font-medium text-gray-600 dark:text-gray-300">{{ __('Last successful research') }}</dt>
                    <dd>{{ $feature->last_successful_research_at?->toDateTimeString() ?? __('Never') }}</dd>
                    <dt class="font-medium text-gray-600 dark:text-gray-300">{{ __('Next scheduled research') }}</dt>
                    <dd>{{ $feature->next_research_at?->toDateTimeString() ?? __('Not scheduled') }}</dd>
                    <dt class="font-medium text-gray-600 dark:text-gray-300">{{ __('Module cost limit') }}</dt>
                    <dd>{{ $feature->research_cost_limit !== null ? '$'.number_format((float) $feature->research_cost_limit, 4) : __('Not set') }}</dd>
                </dl>
            </div>

            @if ($feature->limitations)
                <p class="greplio-supporting mt-4"><strong>{{ __('Limitations') }}:</strong> {{ $feature->limitations }}</p>
            @endif
            @if ($feature->safety_requirements)
                <p class="greplio-supporting mt-1"><strong>{{ __('Safety') }}:</strong> {{ $feature->safety_requirements }}</p>
            @endif

            <div class="mt-4 flex flex-wrap gap-3">
                <x-filament::button
                    wire:click="runResearch"
                    wire:loading.attr="disabled"
                    wire:target="runResearch"
                    icon="heroicon-o-magnifying-glass"
                >
                    {{ __('Run research') }}
                </x-filament::button>
                <x-filament::button
                    wire:click="toggleResearchPause"
                    color="gray"
                    icon="heroicon-o-pause"
                >
                    {{ $feature->research_status === 'paused' ? __('Resume research') : __('Pause research') }}
                </x-filament::button>
                <x-filament::button
                    wire:click="mountAction('editSchedule')"
                    color="gray"
                    icon="heroicon-o-calendar-days"
                >
                    {{ __('Edit research settings') }}
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('In use now') }}</x-slot>
            <x-slot name="description">{{ __('What each operation of this module runs. Changes go through a proposal below and can be rolled back there.') }}</x-slot>

            <p class="text-sm font-semibold">{{ __('Knowledge') }}: {{ $activeKnowledge ? 'v'.$activeKnowledge->version.' · '.$activeKnowledge->title : __('No approved version') }}</p>
            <ul class="mt-2 space-y-3">
                @forelse ($this->inUse() as $row)
                    <li class="text-sm">
                        <span class="font-semibold">{{ $row['key'] }} v{{ $row['prompt']->version }}</span>
                        · {{ $row['provider'] }} / {{ $row['model'] }} · {{ $row['state'] }}
                        @if ($row['changeable'])
                            <x-filament::button size="xs" color="gray" class="ms-2" wire:click="mountAction('changeModel', { promptId: {{ $row['prompt']->id }} })">{{ __('Propose another model') }}</x-filament::button>
                        @endif
                        @if ($row['editable'])
                            <x-filament::button size="xs" color="gray" class="ms-2" wire:click="mountAction('editWording', { promptId: {{ $row['prompt']->id }} })">{{ __('Edit wording') }}</x-filament::button>
                        @endif
                    </li>
                @empty
                    <li class="greplio-supporting">{{ __('No prompt of this module is running.') }}</li>
                @endforelse
            </ul>
            @if ($this->adviceKnowledge() !== [])
                <p class="mt-3 text-sm font-semibold">{{ __('Knowledge read by the weekly advice') }}</p>
                <p class="greplio-supporting">{{ collect($this->adviceKnowledge())->map(fn ($version, $name) => "{$name}: {$version}")->implode(' · ') }}</p>
            @endif
        </x-filament::section>

        <x-filament::section collapsible>
            <x-slot name="heading">{{ __('Evaluations') }}</x-slot>
            <x-slot name="description">{{ __('Deterministic safety checks are authoritative. AI evaluation adds evidence but cannot activate a proposal.') }}</x-slot>

            <div class="space-y-3">
                @forelse ($this->evaluations() as $evaluation)
                    <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold">{{ __('Evaluation') }} #{{ $evaluation->id }}</span>
                            <x-filament::badge :color="$evaluation->passed ? 'success' : ($evaluation->status === 'failed' ? 'danger' : 'gray')">
                                {{ $evaluation->passed ? __('Passed') : ucfirst($evaluation->status) }}
                            </x-filament::badge>
                        </div>
                        <p class="greplio-supporting mt-1">{{ $evaluation->summary ?: $evaluation->error_message }}</p>
                        <details class="mt-2">
                            <summary class="cursor-pointer text-sm font-semibold">{{ __('Inspect deterministic and AI evaluation') }}</summary>
                            <pre class="mt-2 overflow-x-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ json_encode(['deterministic' => $evaluation->deterministic_results, 'ai' => $evaluation->ai_results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    </div>
                @empty
                    <p class="greplio-supporting">{{ __('No evaluation exists.') }}</p>
                @endforelse
            </div>
        </x-filament::section>

        <x-filament::section collapsible>
            <x-slot name="heading">{{ __('Research history') }}</x-slot>
            <x-slot name="description">{{ __('Structured findings, verified citations, no-change outcomes, failures and estimated costs.') }}</x-slot>

            <div class="space-y-4">
                @forelse ($this->researchRuns() as $run)
                    <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::badge :color="$run->status === 'completed' ? 'success' : ($run->status === 'failed' ? 'danger' : 'gray')">
                                {{ ucfirst($run->status) }}
                            </x-filament::badge>
                            <span class="text-sm font-semibold">{{ $run->trigger }}</span>
                            <span class="text-sm text-gray-500">{{ $run->created_at?->toDateTimeString() }}</span>
                            @if ($run->no_change)
                                <x-filament::badge color="info">{{ __('No material change') }}</x-filament::badge>
                            @endif
                        </div>
                        <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ $run->summary ?: $run->error_message }}</p>
                        <p class="greplio-supporting mt-1">
                            {{ $run->provider }} / {{ $run->model }}
                            · {{ $run->source_count }} {{ __('source(s)') }}
                            · {{ $run->search_call_count }} {{ __('search call(s)') }}
                            · {{ $run->input_tokens ?? 0 }} input tokens
                            · {{ $run->output_tokens ?? 0 }} output tokens
                            · {{ $run->estimated_cost !== null ? '$'.number_format((float) $run->estimated_cost, 6).' estimated' : __('Cost unavailable') }}
                        </p>
                        @if ($run->sources->isNotEmpty())
                            <ul class="mt-2 space-y-1 text-sm">
                                @foreach ($run->sources as $source)
                                    <li>
                                        <a class="text-primary-600 underline dark:text-primary-400" href="{{ $source->url }}" target="_blank" rel="noopener noreferrer">
                                            {{ $source->title ?: $source->domain }}
                                        </a>
                                        · {{ ucfirst($source->classification) }}
                                        · {{ ucfirst($source->evidence_strength) }}
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @empty
                    <p class="greplio-supporting">{{ __('No research has run for this module.') }}</p>
                @endforelse
            </div>
        </x-filament::section>

        <x-filament::section collapsible>
            <x-slot name="heading">{{ __('Knowledge versions') }}</x-slot>
            <x-slot name="description">{{ __('Approved operational guidance is versioned and immutable. Proposed knowledge remains a draft until approved.') }}</x-slot>

            <div class="space-y-3">
                @forelse ($this->knowledgeVersions() as $knowledge)
                    <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold">v{{ $knowledge->version }} · {{ $knowledge->title }}</span>
                            <x-filament::badge :color="$knowledge->status === 'active' ? 'success' : 'gray'">{{ ucfirst($knowledge->status) }}</x-filament::badge>
                        </div>
                        <p class="greplio-supporting mt-1">{{ $knowledge->summary }}</p>
                        <details class="mt-2">
                            <summary class="cursor-pointer text-sm font-semibold">{{ __('Inspect guidance and evidence references') }}</summary>
                            <pre class="mt-2 overflow-x-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ json_encode($knowledge->content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    </div>
                @empty
                    <p class="greplio-supporting">{{ __('No knowledge version exists yet.') }}</p>
                @endforelse
            </div>
        </x-filament::section>

        <x-filament::section collapsible>
            <x-slot name="heading">{{ __('Prompt registry and composed previews') }}</x-slot>
            <x-slot name="description">{{ __('Every research, synthesis, generation and evaluation prompt is visible with its variables and effective synthetic-data preview.') }}</x-slot>

            <div class="space-y-4">
                @foreach ($this->prompts() as $prompt)
                    <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold">{{ $prompt->key }} · v{{ $prompt->version }}</span>
                            <x-filament::badge :color="$prompt->status === 'active' ? 'success' : 'gray'">{{ ucfirst($prompt->status) }}</x-filament::badge>
                        </div>
                        <p class="greplio-supporting mt-1">{{ $prompt->purpose }}</p>
                        <details class="mt-2">
                            <summary class="cursor-pointer text-sm font-semibold">{{ __('Inspect prompt and variables') }}</summary>
                            <pre class="mt-2 overflow-x-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ "SYSTEM\n".$prompt->system_template."\n\nUSER\n".$prompt->user_template }}</pre>
                            <p class="greplio-supporting mt-2">{{ __('Variables') }}: {{ implode(', ', (array) $prompt->variables) }}</p>
                            <p class="greplio-supporting mt-1">{{ __('Model settings') }}: <code>{{ json_encode($prompt->model_settings, JSON_UNESCAPED_SLASHES) }}</code></p>
                            <details class="mt-2">
                                <summary class="cursor-pointer text-sm font-semibold">{{ __('Structured output schema') }}</summary>
                                <pre class="mt-2 overflow-x-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ json_encode($prompt->output_schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                            </details>
                            <p class="greplio-supporting mt-2">{{ __('Checksum') }}: <code class="break-all">{{ $prompt->checksum }}</code></p>
                        </details>
                    </div>
                @endforeach
            </div>

            <div class="mt-5 space-y-3">
                <h3 class="greplio-section-title">{{ __('Effective composed previews') }}</h3>
                @foreach ($this->promptPreviews() as $preview)
                    <details class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <summary class="cursor-pointer text-sm font-semibold">{{ $preview['prompt']->key }} v{{ $preview['prompt']->version }}</summary>
                        <pre class="mt-2 overflow-x-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ $preview['preview'] }}</pre>
                    </details>
                @endforeach
            </div>

            @if ($this->promptComparisons() !== [])
                <div class="mt-5 space-y-3">
                    <h3 class="greplio-section-title">{{ __('Version comparisons') }}</h3>
                    @foreach ($this->promptComparisons() as $comparison)
                        <div class="grid gap-3 lg:grid-cols-2">
                            @foreach ($comparison['versions'] as $version)
                                <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                    <p class="text-sm font-semibold">{{ $comparison['key'] }} v{{ $version->version }} · {{ ucfirst($version->status) }}</p>
                                    <p class="greplio-supporting mt-1">{{ __('Checksum') }}: <code>{{ $version->checksum }}</code></p>
                                    <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-white/5">{{ "SYSTEM\n".$version->system_template."\n\nUSER\n".$version->user_template }}</pre>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        <x-filament::section collapsible>
            <x-slot name="heading">{{ __('Proposals and evaluations') }}</x-slot>
            <x-slot name="description">{{ __('Research creates a proposal only when knowledge materially changes. Evaluation does not activate anything automatically.') }}</x-slot>

            <div class="space-y-4">
                @forelse ($this->proposals() as $proposal)
                    <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10" data-testid="proposal-{{ $proposal->id }}">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold">{{ __('Proposal') }} #{{ $proposal->id }}</span>
                            <x-filament::badge color="gray">{{ ucfirst($proposal->status) }}</x-filament::badge>
                            <x-filament::badge :color="$proposal->evaluation_status === 'passed' ? 'success' : ($proposal->evaluation_status === 'failed' ? 'danger' : 'gray')">
                                {{ __('Evaluation') }}: {{ ucfirst($proposal->evaluation_status) }}
                            </x-filament::badge>
                            <span class="text-sm text-gray-500">{{ $proposal->knowledgeVersion?->title }}</span>
                        </div>
                        <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ $proposal->rationale }}</p>

                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-filament::button size="sm" color="gray" icon="heroicon-o-beaker" wire:click="evaluateProposal({{ $proposal->id }})">
                                {{ __('Run evaluation') }}
                            </x-filament::button>
                            @if ($proposal->status === 'evaluated' && $proposal->evaluation_status === 'passed')
                                <x-filament::button size="sm" icon="heroicon-o-check" wire:click="approveProposal({{ $proposal->id }})" data-testid="approve-proposal">
                                    {{ __('Approve') }}
                                </x-filament::button>
                            @endif
                            @if (! in_array($proposal->status, ['active', 'rejected', 'rolled_back'], true))
                                <x-filament::button size="sm" color="danger" icon="heroicon-o-x-mark" wire:click="rejectProposal({{ $proposal->id }})">
                                    {{ __('Reject') }}
                                </x-filament::button>
                            @endif
                            @if ($proposal->status === 'approved')
                                <x-filament::button
                                    size="sm"
                                    icon="heroicon-o-rocket-launch"
                                    data-testid="activate-proposal"
                                    wire:click="mountAction('activateProposal', { proposalId: {{ $proposal->id }} })"
                                >
                                    {{ __('Activate') }}
                                </x-filament::button>
                            @endif
                            @if ($proposal->status === 'active')
                                <x-filament::button
                                    size="sm"
                                    color="danger"
                                    icon="heroicon-o-arrow-uturn-left"
                                    data-testid="rollback-proposal"
                                    wire:click="mountAction('rollbackProposal', { proposalId: {{ $proposal->id }} })"
                                >
                                    {{ __('Roll back') }}
                                </x-filament::button>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="greplio-supporting">{{ __('No improvement proposal exists.') }}</p>
                @endforelse
            </div>
        </x-filament::section>

        <x-filament::section collapsible>
            <x-slot name="heading">{{ __('History, costs and activation audit') }}</x-slot>
            <x-slot name="description">{{ __('Provider/model, token use, estimated cost, operations and explicit approval or rollback events.') }}</x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left dark:border-white/10">
                            <th class="py-2 pe-3">{{ __('Time') }}</th>
                            <th class="py-2 pe-3">{{ __('Operation') }}</th>
                            <th class="py-2 pe-3">{{ __('Provider / model') }}</th>
                            <th class="py-2 pe-3">{{ __('Prompt') }}</th>
                            <th class="py-2 pe-3">{{ __('Knowledge') }}</th>
                            <th class="py-2 pe-3">{{ __('Tokens') }}</th>
                            <th class="py-2 pe-3">{{ __('Duration') }}</th>
                            <th class="py-2">{{ __('Estimated cost') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->executions() as $execution)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-2 pe-3">{{ $execution->created_at?->toDateTimeString() }}</td>
                                <td class="py-2 pe-3">{{ $execution->operation }} · {{ $execution->status }}</td>
                                <td class="py-2 pe-3">{{ $execution->provider }} / {{ $execution->model }}</td>
                                <td class="py-2 pe-3">{{ $execution->prompt ? $execution->prompt->key.' v'.$execution->prompt->version : '—' }}</td>
                                <td class="py-2 pe-3">{{ $execution->knowledgeVersion ? 'v'.$execution->knowledgeVersion->version : '—' }}</td>
                                <td class="py-2 pe-3">{{ $execution->input_tokens ?? 0 }} / {{ $execution->output_tokens ?? 0 }}</td>
                                <td class="py-2 pe-3">{{ $execution->duration_ms !== null ? $execution->duration_ms.' ms' : '—' }}</td>
                                <td class="py-2">{{ $execution->estimated_cost !== null ? '$'.number_format((float) $execution->estimated_cost, 6) : __('Unavailable') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="py-3 text-gray-500">{{ __('No AI execution history.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-5 space-y-2">
                @foreach ($this->activationEvents() as $event)
                    <p class="text-sm text-gray-700 dark:text-gray-300">
                        {{ $event->created_at?->toDateTimeString() }} · {{ ucfirst($event->action) }}
                        · {{ __('actor') }} #{{ $event->actor_id ?? 'system' }}
                    </p>
                @endforeach
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
