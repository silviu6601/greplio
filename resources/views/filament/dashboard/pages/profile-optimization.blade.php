<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $audit = $this->latestAudit();
        $plan = $this->activePlan();
    @endphp

    <div class="greplio-focused-flow">
        <header class="space-y-2">
            <p class="greplio-supporting">{{ $location->name }}</p>
            <h1 class="greplio-page-title">{{ __('Profile growth plan') }}</h1>
            <p class="greplio-body">
                {{ __("I review what Google currently shows, compare it with what I know is accurate, and only ask you about changes that are safe and useful.") }}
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
            <section class="space-y-4" aria-labelledby="profile-audit-summary">
                <h2 id="profile-audit-summary" class="greplio-section-title">{{ __('What I found') }}</h2>
                <p class="text-gray-700 dark:text-gray-300">{{ $audit->summary }}</p>

                <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                    @foreach ($plan->actions()->orderBy('priority')->get() as $action)
                        <li wire:key="profile-action-{{ $action->id }}" class="py-3">
                            <div class="flex items-start gap-3">
                                <x-filament::icon icon="heroicon-o-sparkles" class="greplio-action-icon mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="font-bold text-gray-950 dark:text-white">{{ $action->title }}</h3>
                                        <x-filament::badge color="gray">{{ str_replace('_', ' ', ucfirst($action->status)) }}</x-filament::badge>
                                    </div>
                                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $action->purpose }}</p>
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
                {{ __("I'll show your profile findings here after my first review.") }}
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
