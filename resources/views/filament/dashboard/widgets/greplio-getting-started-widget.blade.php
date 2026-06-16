<x-filament-widgets::widget>
    @php
        $summary = $this->setupSummary();
        $percent = $summary === null ? 0 : max(0, min(100, (int) $summary['percent']));
    @endphp

    <x-filament::section>
        <div class="space-y-5 rounded-lg border border-amber-300 bg-amber-50/70 p-5 ring-1 ring-amber-200 dark:border-amber-400/30 dark:bg-amber-500/10 dark:ring-amber-400/20" data-greplio-getting-started-card>
            <div class="flex gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700 ring-1 ring-amber-200 dark:bg-amber-400/15 dark:text-amber-200 dark:ring-amber-300/20" data-attention-icon>
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5" />
                </div>
                <div>
                    <p class="text-sm font-semibold text-amber-800 dark:text-amber-200">{{ __('Getting started') }}</p>
                    <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ __('Finish setting up Greplio') }}</h2>
                    <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Complete these steps to start monitoring reviews, risks, profile performance, replies, and growth opportunities.') }}
                    </p>
                </div>
            </div>

            @if ($summary !== null)
                <div>
                    <div class="flex items-center justify-between text-sm text-gray-600 dark:text-gray-300">
                        <span>{{ __('Setup progress: :completed of :total complete / :percent%', ['completed' => $summary['completed'], 'total' => $summary['total'], 'percent' => $percent]) }}</span>
                        <span>{{ __('Next step: :step', ['step' => $summary['next_label']]) }}</span>
                    </div>
                    <div class="mt-2 h-2 rounded-full bg-gray-100 dark:bg-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}">
                        <div class="h-2 rounded-full bg-amber-600 dark:bg-amber-400" style="width: {{ $percent }}%; min-width: {{ $percent > 0 && $percent < 100 ? '0.5rem' : '0' }}"></div>
                    </div>
                </div>

                <ol class="grid gap-3 lg:grid-cols-3">
                    @foreach ($summary['steps'] as $step)
                        <li class="rounded-lg border bg-white/80 p-3 dark:bg-gray-950/50 {{ $step['current'] ? 'border-amber-300 dark:border-amber-400/30' : 'border-gray-200 dark:border-gray-800' }}">
                            <div class="flex items-start gap-3">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-semibold {{ $step['completed'] ? 'bg-emerald-600 text-white' : ($step['current'] ? 'bg-amber-600 text-white dark:bg-amber-400 dark:text-gray-950' : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300') }}">
                                    @if ($step['completed'])
                                        <x-filament::icon icon="heroicon-o-check" class="h-4 w-4" />
                                    @else
                                        {{ $step['number'] }}
                                    @endif
                                </span>
                                <div>
                                    <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $step['label'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $step['completed'] ? __('Complete') : ($step['current'] ? __('Next step') : __('Pending')) }}</div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif

            <div class="flex flex-wrap gap-3">
                <a href="{{ $this->setupUrl() }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                    {{ __('Open setup guide') }}
                </a>
                <a href="{{ $this->documentationUrl() }}" class="inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                    {{ __('Learn how Greplio works') }}
                </a>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
