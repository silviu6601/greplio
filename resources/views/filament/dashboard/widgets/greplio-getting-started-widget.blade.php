<x-filament-widgets::widget>
    @php
        $summary = $this->setupSummary();
        $journey = $this->activationJourney();
        $percent = $summary === null ? 0 : max(0, min(100, (int) $summary['percent']));
        $complete = (bool) ($summary['complete'] ?? false);
        $primaryUrl = $this->primarySetupUrl($summary);
        $primaryLabel = $this->primarySetupLabel($summary);
    @endphp

    <x-filament::section>
        <div class="space-y-5 rounded-lg border border-gray-200 bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:border-gray-800 dark:bg-gray-900 dark:ring-white/10" data-greplio-getting-started-card>
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="flex gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg {{ $complete ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20' }} ring-1" data-attention-icon>
                        <x-filament::icon :icon="$complete ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" class="h-5 w-5" />
                    </div>
                    <div>
                        <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $complete ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20' }} ring-1">{{ $complete ? __('Monitoring ready') : __('Setup required') }}</span>
                        <h2 class="mt-2 text-xl font-semibold text-gray-950 dark:text-white">{{ $complete ? __('Monitoring is ready') : __('Start by connecting Google') }}</h2>
                        <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                            {{ $complete ? __('Google is connected and Greplio is syncing reviews, ratings, reply opportunities, risks, and growth signals.') : __('Connect your Google Business Profile so Greplio can sync your official rating, total reviews, recent reviews, and profile status.') }}
                        </p>
                        @if ($summary['role_notice'] ?? null)
                            <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800">{{ $summary['role_notice'] }}</p>
                        @else
                            <div class="mt-4 flex flex-wrap gap-3">
                                <a href="{{ $primaryUrl }}" class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400" data-primary-onboarding-cta>
                                    <x-filament::icon icon="heroicon-o-link" class="h-4 w-4" />
                                    {{ $primaryLabel }}
                                </a>
                                <a href="{{ $this->setupUrl() }}" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                                    {{ __('View setup guide') }}
                                </a>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="rounded-lg bg-gray-50 p-3 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-200 dark:ring-gray-800">
                    @if ($summary !== null)
                        <div class="flex items-center justify-between gap-3">
                            <span class="font-medium">{{ __('Setup progress') }}</span>
                            <span>{{ __(':completed of :total complete', ['completed' => $summary['completed'], 'total' => $summary['total']]) }} / {{ $percent }}%</span>
                        </div>
                        <div class="mt-2 h-2 rounded-full bg-white ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}">
                            <div class="h-2 rounded-full bg-teal-600" style="width: {{ $percent }}%; min-width: {{ $percent > 0 && $percent < 100 ? '0.5rem' : '0' }}"></div>
                        </div>
                        <div class="mt-2 font-medium text-gray-950 dark:text-white">{{ __('Next: :step', ['step' => $summary['next_label']]) }}</div>
                    @endif
                </div>
            </div>

            @if ($summary !== null)
                <div class="border-t border-gray-200 pt-4 dark:border-gray-800">
                    <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Setup path') }}</p>
                    <ol class="mt-3 grid gap-2 md:grid-cols-2 xl:grid-cols-6">
                    @foreach ($summary['steps'] as $step)
                        <li class="rounded-md px-2 py-2 {{ $step['current'] ? 'bg-teal-50 ring-1 ring-teal-200 dark:bg-teal-500/10 dark:ring-teal-400/20' : '' }}" title="{{ $step['helper'] }}">
                            <div class="flex items-start gap-2">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $step['completed'] ? 'bg-emerald-600 text-white' : ($step['current'] ? 'bg-teal-600 text-white' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400') }}">{{ $step['number'] }}</span>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <x-filament::icon :icon="$step['icon']" class="h-4 w-4 {{ $step['current'] ? 'text-teal-700 dark:text-teal-300' : 'text-gray-400' }}" />
                                        <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $step['label'] }}</div>
                                    </div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $step['completed'] ? __('Complete') : ($step['current'] ? __('Next step') : __('Pending')) }}</div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                    </ol>
                </div>
            @endif

            @if ($journey !== null)
                <div class="mt-4 rounded-lg border border-teal-200 bg-teal-50 p-4 dark:border-teal-500/20 dark:bg-teal-500/10" data-greplio-activation-journey>
                    <p class="text-xs font-semibold uppercase tracking-wide text-teal-800 dark:text-teal-300">{{ __('GET GREPLIO WORKING') }}</p>
                    <div class="mt-2 flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div class="min-w-0">
                            <p class="text-sm text-gray-800 dark:text-gray-200">
                                <span class="font-medium text-gray-950 dark:text-white">{{ $journey['stage_label'] }}</span>
                                @if ($journey['next_copy'])
                                    — {{ $journey['next_copy'] }}
                                @endif
                            </p>
                            @if (count($journey['completed'] ?? []))
                                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                                    {{ __('Complete: :list', ['list' => implode(' · ', array_column($journey['completed'], 'label'))]) }}
                                </p>
                            @endif
                        </div>
                        @if (($journey['primary_cta']['url'] ?? null) !== null)
                            <a href="{{ $journey['primary_cta']['url'] }}" class="inline-flex shrink-0 items-center gap-2 rounded-md bg-teal-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400" data-activation-primary-cta>
                                {{ $journey['primary_cta']['label'] }}
                                <x-filament::icon icon="heroicon-o-arrow-right" class="h-4 w-4" />
                            </a>
                        @endif
                    </div>
                    <p class="mt-3 text-xs text-gray-600 dark:text-gray-400">
                        {{ __('Notifications are optional — you can add email, web push, or mobile app alerts anytime.') }}
                        @if ($journey['stage'] === 'account_ready')
                            · <a href="{{ $this->salesDemoUrl() }}" class="font-medium text-teal-800 underline dark:text-teal-300">{{ __('Or explore a sample business first') }}</a>
                        @endif
                    </p>
                </div>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
