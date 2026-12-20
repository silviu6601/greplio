<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $audit = $this->latestAudit();
        $auditAttempt = $this->latestAuditAttempt();
        $plan = $this->activePlan();
        $cards = $this->cards();
        $completed = $this->completedActions();
        $monitoring = $this->monitoringScan();
        $openHistory = $this->openHistory();
        $serviceDecisions = $this->serviceDecisions();
        $actionOpportunities = $this->actionOpportunities();
    @endphp

    <div class="greplio-focused-flow">
        <header class="space-y-2">
            <p class="greplio-supporting">{{ $location->name }}</p>
            <h1 class="greplio-page-title">{{ __('My AI Manager') }}</h1>
            <p class="greplio-body">
                {{ __("I keep your Google Business Profile accurate and growing. Here is what I've found, prepared and finished — and where I need your one quick decision.") }}
            </p>
        </header>

        @if (in_array($location->google_connection_status, ['connecting', 'error'], true) || $this->profileReadFailed())
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" role="status">
                @if (in_array($location->google_connection_status, ['connecting', 'error'], true))
                    <p class="font-semibold">{{ __('Your Google authorization is saved.') }}</p>
                    <p class="mt-1">{{ __("I couldn't read the current profile yet, so I will not present or change stale information. I'll keep your authorization and you can retry the read here.") }}</p>
                @else
                    <p class="font-semibold">{{ __('The latest profile read failed.') }}</p>
                    <p class="mt-1">
                        @if ($lastSuccessful = $this->lastSuccessfulProfileRead())
                            {{ __('The last successful read was on :date. Nothing below is presented as the current Google profile.', ['date' => $lastSuccessful->captured_at?->isoFormat('LL')]) }}
                        @else
                            {{ __('Greplio has not read this profile successfully yet, so nothing below is presented as the current Google profile.') }}
                        @endif
                    </p>
                @endif
                @if ($this->canManageLocation($location))
                    <x-filament::button wire:click="checkGoogle" color="gray" icon="heroicon-o-arrow-path" class="mt-3 min-h-11">
                        {{ __('Read my Google profile again') }}
                    </x-filament::button>
                @endif
            </div>
        @endif

        @if (in_array($auditAttempt?->status, ['queued', 'running'], true))
            <p role="status" class="greplio-supporting">
                {{ __("I'm reviewing your Google Business Profile now.") }}
            </p>
        @elseif ($auditAttempt?->status === 'failed')
            <div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-500/10 dark:text-danger-300" role="status">
                <p class="font-semibold">{{ __("I couldn't finish the profile review.") }}</p>
                <p class="mt-1">{{ __($auditAttempt->error_message) }}</p>
                <p class="mt-2">
                    @if ($this->lastSuccessfulProfileRead())
                        {{ __('Your Google profile was retrieved. AI recommendations are temporarily unavailable. I kept the verified profile facts below.') }}
                    @else
                        {{ __('I could not retrieve your Google profile, so no profile facts are shown.') }}
                    @endif
                </p>
                @if ($this->canManageLocation($location))
                    <x-filament::button wire:click="retryAudit" color="gray" icon="heroicon-o-arrow-path" class="mt-3 min-h-11">
                        {{ __('Try my review again') }}
                    </x-filament::button>
                @endif
            </div>
            @if ($this->lastSuccessfulProfileRead() && $cards->isNotEmpty())
                <section class="space-y-4" aria-labelledby="manager-verified-facts">
                    <h2 id="manager-verified-facts" class="greplio-section-title">{{ __('Verified Google profile facts') }}</h2>
                    <p class="greplio-supporting">
                        {{ __('These values come from the most recent successful Google read. They stay visible even when my recommendations are unavailable.') }}
                    </p>
                    @include('filament.dashboard.pages.partials.profile-cards')
                </section>
            @endif
        @elseif ($audit && $plan && ! in_array($location->google_connection_status, ['connecting', 'error'], true) && ! $this->profileReadFailed())
            <section class="space-y-4" aria-labelledby="manager-overview">
                <h2 id="manager-overview" class="greplio-section-title">{{ __('Your profile at a glance') }}</h2>
                <p class="text-gray-700 dark:text-gray-300">{{ $this->atAGlanceSummary() }}</p>
                @if ($this->profileReadStale() && ($lastSuccessful = $this->lastSuccessfulProfileRead()))
                    <p class="text-xs text-amber-700 dark:text-amber-300">
                        {{ __('Connected, but this is from my last successful read on :date. I will refresh it before preparing any change.', ['date' => $lastSuccessful->captured_at?->isoFormat('LL')]) }}
                    </p>
                @endif
            </section>

            @if ($actionOpportunities->isNotEmpty())
                <section class="space-y-3" aria-labelledby="action-center">
                    <h2 id="action-center" class="greplio-section-title">{{ __('Recommended improvements') }}</h2>
                    <p class="text-sm text-gray-600 dark:text-gray-400">
                        {{ __('These are the qualified growth opportunities Greplio found. I only prepare changes for services the business actually provides.') }}
                    </p>
                    <div class="grid gap-3">
                        @foreach ($actionOpportunities as $opportunity)
                            <article wire:key="action-opportunity-{{ $opportunity->id }}" class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-filament::badge color="{{ $opportunity->priority === 'high' ? 'success' : ($opportunity->priority === 'medium' ? 'warning' : 'gray') }}">
                                                {{ $this->opportunityLifecycleLabel($opportunity) }}
                                            </x-filament::badge>
                                            <span class="text-xs text-gray-500">
                                                {{ round((float) $opportunity->score) }}/100{{ ($label = $this->evidenceCoverageLabel($opportunity)) !== null ? ' · '.$label : '' }}
                                            </span>
                                        </div>
                                        <p class="mt-2 font-semibold text-gray-950 dark:text-white">{{ $opportunity->title }}</p>
                                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $opportunity->summary }}</p>
                                        @if ($opportunity->offering)
                                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                                <span class="font-medium">{{ __('Service') }}:</span> {{ $opportunity->offering }}
                                            </p>
                                        @endif
                                    </div>

                                    @if ($this->canManageLocation($location) && $opportunity->offering && in_array($opportunity->type, ['competitor_gap', 'measurement_needed', 'unconfirmed_service', 'profile_improvement'], true))
                                        <div class="shrink-0">
                                            <x-filament::button wire:click="prepareService({{ $opportunity->id }})" color="primary" size="sm" class="min-h-11">
                                                {{ __('Prepare improvement') }}
                                            </x-filament::button>
                                        </div>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif

            @include('filament.dashboard.pages.partials.profile-cards')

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

            @if ($serviceDecisions->isNotEmpty())
                <section class="space-y-3" aria-labelledby="manager-service-decisions">
                    <h2 id="manager-service-decisions" class="greplio-section-title">{{ __('Your service answers') }}</h2>
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($serviceDecisions as $decision)
                            <li wire:key="service-decision-{{ $decision->id }}" class="py-3">
                                <p class="font-semibold text-gray-950 dark:text-white">{{ $decision->subject_key }}</p>
                                <p class="text-sm text-gray-600 dark:text-gray-400">
                                    @if ($decision->declinesService())
                                        {{ __('You declined this service. Greplio will not prepare it.') }}
                                    @elseif ($decision->isDeferred())
                                        {{ __('You asked Greplio to ask again later.') }}
                                    @elseif ($decision->confirmsService())
                                        {{ __('You confirmed this service. Greplio can prepare a change when needed.') }}
                                    @else
                                        {{ __('No decision recorded.') }}
                                    @endif
                                </p>
                                <p class="text-xs text-gray-500">{{ $decision->decided_at?->isoFormat('LL') }}</p>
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
        @elseif ($audit && $plan)
            <p class="greplio-supporting">
                {{ __('I have a saved review, but my latest profile read did not succeed. I will not present it as the current Google profile until a fresh read succeeds.') }}
            </p>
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
