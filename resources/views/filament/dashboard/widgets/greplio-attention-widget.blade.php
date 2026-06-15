<x-filament-widgets::widget>
    @php
        $data = $this->dashboardData();
        $attentionItems = $data['what_needs_attention'];
        $activityItems = $data['recent_activity'];
    @endphp

    <x-filament::section>
        <div class="grid gap-6 lg:grid-cols-2" data-main-dashboard-attention>
            <div>
                <div>
                    <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('What needs attention') }}</p>
                    <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Today') }}</h2>
                </div>
                <div class="mt-4 space-y-2">
                    @forelse ($attentionItems as $item)
                        <div class="flex items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['source'] }}</p>
                            </div>
                            <span class="text-lg font-semibold text-gray-950 dark:text-white">{{ $item['value'] }}</span>
                        </div>
                    @empty
                        <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                            {{ __('No open risk alerts. Greplio will flag reviews that may need attention.') }}
                        </p>
                    @endforelse
                </div>
            </div>

            <div>
                <div>
                    <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Recent activity') }}</p>
                    <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Monitoring updates') }}</h2>
                </div>
                <div class="mt-4 space-y-2">
                    @forelse ($activityItems as $item)
                        <div class="rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $item['source'] }} · {{ \Illuminate\Support\Carbon::parse($item['happened_at'])->diffForHumans() }}
                            </p>
                        </div>
                    @empty
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('Greplio is starting monitoring. Recent activity appears after syncs, reviews, drafts, alerts, suggestions, or tasks are created.') }}
                        </p>
                    @endforelse
                </div>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
