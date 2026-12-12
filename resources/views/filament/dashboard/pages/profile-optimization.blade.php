<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $audit = $this->latestAudit();
        $plan = $this->activePlan();
        $discovered = $this->discoveredFacts();
        $prepared = $this->preparedActions();
        $approvals = $this->approvalActions();
        $completed = $this->completedActions();
        $monitoring = $this->monitoringScan();
        $customerInput = $this->customerInputActions();
        $openHistory = $this->openHistory();
        $checklist = $this->profileChecklist();
    @endphp

    <div class="greplio-focused-flow">
        <header class="space-y-2">
            <p class="greplio-supporting">{{ $location->name }}</p>
            <h1 class="greplio-page-title">{{ __('My AI Manager') }}</h1>
            <p class="greplio-body">
                {{ __("I keep your Google Business Profile accurate and growing. Here is what I've found, prepared and finished — and where I need your one quick decision.") }}
            </p>
        </header>

        @if (in_array($audit?->status, ['queued', 'running'], true))
            <p role="status" class="greplio-supporting">
                {{ __("I'm reviewing your Google Business Profile now.") }}
            </p>
        @elseif ($audit?->status === 'failed')
            <div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                <p class="font-semibold">{{ __("I couldn't finish the profile review.") }}</p>
                <p class="mt-1">{{ $audit->error_message }}</p>
                @if ($this->canManageLocation($location))
                    <x-filament::button wire:click="retryAudit" color="gray" icon="heroicon-o-arrow-path" class="mt-3 min-h-11">
                        {{ __('Try my review again') }}
                    </x-filament::button>
                @endif
            </div>
        @elseif ($audit && $plan)
            <section class="space-y-4" aria-labelledby="manager-overview">
                <h2 id="manager-overview" class="greplio-section-title">{{ __('Your profile at a glance') }}</h2>
                <p class="text-gray-700 dark:text-gray-300">{{ $audit->summary }}</p>
            </section>

            @if ($discovered->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-discovered">
                    <h2 id="manager-discovered" class="greplio-section-title">{{ __('What I have discovered') }}</h2>
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($discovered as $fact)
                            <li class="flex items-start gap-3 py-3">
                                <x-filament::icon icon="heroicon-o-magnifying-glass" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $fact->key }}</p>
                                    <p class="text-sm text-gray-700 dark:text-gray-300">{{ $this->displayProposed($fact->value) ?: __('Observed, still verifying details.') }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($prepared->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-prepared">
                    <h2 id="manager-prepared" class="greplio-section-title">{{ __('What I have prepared') }}</h2>
                    <p class="greplio-supporting">{{ __("Draft content I created from what I know about your business. Nothing is public until you approve it.") }}</p>
                    <ul class="space-y-3">
                        @foreach ($prepared as $action)
                            <li wire:key="prepared-{{ $action->id }}" class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                <h3 class="font-bold text-gray-950 dark:text-white">{{ $action->title }}</h3>
                                @if (($proposed = $this->displayProposed($action->proposed_value)) !== '')
                                    <p class="mt-1 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ $proposed }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($approvals->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-approval">
                    <h2 id="manager-approval" class="greplio-section-title">{{ __('What needs your approval') }}</h2>
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($approvals as $action)
                            <li wire:key="approval-{{ $action->id }}" class="py-3">
                                <div class="flex items-start gap-3">
                                    <x-filament::icon icon="heroicon-o-check-circle" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0 text-primary-600" aria-hidden="true" />
                                    <div class="min-w-0 flex-1">
                                        <h3 class="font-bold text-gray-950 dark:text-white">{{ $action->title }}</h3>
                                        @php $change = $this->change($action); @endphp
                                        @if ($change['proposed'] !== '')
                                            <dl class="mt-2 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                                                <div class="min-w-0">
                                                    <dt class="font-semibold text-gray-500">{{ __('Current') }}</dt>
                                                    <dd class="mt-1 whitespace-pre-line break-words text-gray-700 dark:text-gray-300">{{ $change['current'] ?: __('Not set') }}</dd>
                                                </div>
                                                <div class="min-w-0">
                                                    <dt class="font-semibold text-gray-500">{{ __('Proposed') }}</dt>
                                                    <dd class="mt-1 whitespace-pre-line break-words text-gray-950 dark:text-white">{{ $change['proposed'] }}</dd>
                                                </div>
                                            </dl>
                                        @endif
                                        @if ($url = $this->approvalUrl($action))
                                            <x-filament::button tag="a" :href="$url" icon="heroicon-o-check-circle" class="mt-3 min-h-11 w-full sm:w-auto">
                                                {{ __('Review this change') }}
                                            </x-filament::button>
                                        @endif
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($openHistory->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-history">
                    <h2 id="manager-history" class="greplio-section-title">{{ __('Your decisions so far') }}</h2>
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($openHistory as $action)
                            <li wire:key="history-{{ $action->id }}" class="py-3">
                                <p class="font-semibold text-gray-950 dark:text-white">{{ $action->title }}</p>
                                <p class="text-sm text-gray-600 dark:text-gray-400">{{ $this->historyNote($action) }}</p>
                                <p class="text-xs text-gray-500">{{ $action->updated_at->isoFormat('LL') }}</p>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($completed->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-completed">
                    <h2 id="manager-completed" class="greplio-section-title">{{ __('What I have completed') }}</h2>
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($completed as $action)
                            <li wire:key="completed-{{ $action->id }}" class="flex items-start gap-3 py-3">
                                <x-filament::icon icon="heroicon-o-check-badge" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0 text-emerald-600" aria-hidden="true" />
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $action->title }}</p>
                                    <p class="text-sm text-gray-600 dark:text-gray-400">{{ $this->executionLabel($action->execution_status) }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($monitoring)
                <section class="space-y-2" aria-labelledby="manager-monitoring">
                    <h2 id="manager-monitoring" class="greplio-section-title">{{ __('What I am monitoring') }}</h2>
                    <p class="text-gray-700 dark:text-gray-300">{{ $monitoring->summary }}</p>
                    @if ($monitoring->risk_level)
                        <x-filament::badge color="{{ $monitoring->risk_level === 'low' ? 'success' : ($monitoring->risk_level === 'medium' ? 'warning' : 'danger') }}">
                            {{ str_replace('_', ' ', ucfirst($monitoring->risk_level)) }} risk
                        </x-filament::badge>
                    @endif
                </section>
            @endif

            @if ($customerInput->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-input">
                    <h2 id="manager-input" class="greplio-section-title">{{ __('What I need from you') }}</h2>
                    <p class="greplio-supporting">{{ __('Simple questions, no SEO knowledge needed.') }}</p>
                    <ul class="space-y-2">
                        @foreach ($customerInput as $action)
                            <li wire:key="input-{{ $action->id }}" class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                <p class="font-semibold text-gray-950 dark:text-white">{{ $action->title }}</p>
                                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $action->purpose }}</p>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($checklist !== [])
                <section class="space-y-3" aria-labelledby="manager-checklist">
                    <h2 id="manager-checklist" class="greplio-section-title">{{ __('Your profile checklist') }}</h2>
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($checklist as $row)
                            <li class="flex flex-wrap items-start justify-between gap-2 py-3">
                                <div class="min-w-0 flex-1">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ __($row['field']) }}</p>
                                    @if ($row['value'])
                                        <p class="break-words text-sm text-gray-700 dark:text-gray-300">{{ $row['value'] }}</p>
                                    @elseif ($row['owner_action'])
                                        <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('Your part') }}: {{ __($row['owner_action']) }}</p>
                                    @endif
                                </div>
                                <x-filament::badge color="{{ $row['state'] === 'observed' ? 'success' : 'warning' }}">{{ __($row['label']) }}</x-filament::badge>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($audit->section_analysis)
                <section class="space-y-3" aria-labelledby="profile-section-coverage">
                    <h2 id="profile-section-coverage" class="greplio-section-title">{{ __('What I reviewed') }}</h2>
                    <p class="greplio-supporting">
                        {{ __('I checked :assessed applicable profile definitions. Unknown or unavailable information stays visible instead of becoming a guessed change.', ['assessed' => data_get($audit->coverage_summary, 'assessed_definitions', 0)]) }}
                    </p>
                    <div class="space-y-2">
                        @foreach ($audit->section_analysis as $section)
                            <details wire:key="profile-section-{{ md5($section['section']) }}" class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-3 font-semibold">
                                    <span>{{ $section['section'] }}</span>
                                    <span class="text-xs text-gray-500">{{ $section['assessed'] }} {{ __('checked') }}</span>
                                </summary>
                                <dl class="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                                    <div><dt class="text-gray-500">{{ __('Observed') }}</dt><dd class="font-bold">{{ $section['observed'] }}</dd></div>
                                    <div><dt class="text-gray-500">{{ __('Explicit empty') }}</dt><dd class="font-bold">{{ $section['explicit_empty'] }}</dd></div>
                                    <div><dt class="text-gray-500">{{ __('Unknown') }}</dt><dd class="font-bold">{{ $section['unknown'] }}</dd></div>
                                    <div><dt class="text-gray-500">{{ __('Needs confirmation') }}</dt><dd class="font-bold">{{ $section['needs_confirmation'] }}</dd></div>
                                </dl>
                            </details>
                        @endforeach
                    </div>
                </section>
            @endif
        @else
            <p class="greplio-supporting">
                {{ __("I'll show what I've discovered, prepared and need from you here after my first review.") }}
            </p>
        @endif

        @if ($audit?->limitations)
            <section class="space-y-2" aria-labelledby="profile-limitations">
                <h2 id="profile-limitations" class="greplio-section-title">{{ __('What I could not verify') }}</h2>
                <ul class="list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($audit->limitations as $limitation)
                        <li>{{ $limitation }}</li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-filament-panels::page>
