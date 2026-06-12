<x-filament-widgets::widget>
    @php
        $summary = $this->setupSummary();
        $percent = $summary === null ? 0 : max(0, min(100, (int) $summary['percent']));
        $next = $summary['next'] ?? null;
    @endphp

    <x-filament::section>
        <div class="space-y-4" data-greplio-getting-started-card>
            <div>
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Getting started') }}</p>
                <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Build your reputation dashboard') }}</h2>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Connect your first Google Business Profile. Greplio starts monitoring automatically and uses synced data to build your dashboard, alerts, tasks, replies, and reports.') }}
                </p>
            </div>

            @if ($summary !== null)
                <div>
                    <div class="flex items-center justify-between text-sm text-gray-600 dark:text-gray-300">
                        <span>{{ __('Setup progress') }}</span>
                        <span>{{ __(':completed of :total complete', ['completed' => $summary['completed'], 'total' => $summary['total']]) }} / {{ $percent }}%</span>
                    </div>
                    <div class="mt-2 h-2 rounded-full bg-gray-100 dark:bg-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}">
                        <div class="h-2 rounded-full bg-teal-600" style="width: {{ $percent }}%; min-width: {{ $percent > 0 && $percent < 100 ? '0.5rem' : '0' }}"></div>
                    </div>
                </div>

                <p class="text-sm text-gray-600 dark:text-gray-300">
                    @if ($next !== null)
                        {{ __('Next: :step', ['step' => $next['title']]) }}
                    @else
                        {{ __('Setup complete. Review your dashboard, tasks, and reports.') }}
                    @endif
                </p>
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
