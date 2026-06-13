<x-filament-widgets::widget>
    @php
        $data = $this->dashboardData();
        $attentionItems = collect($data['what_needs_attention'])
            ->whereIn('label', [__('Risky reviews'), __('Unanswered reviews'), __('Pending reply drafts')])
            ->take(3);
    @endphp

    <x-filament::section>
        <div data-main-dashboard-attention-summary>
            <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('What needs attention') }}</p>
            <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('What needs attention today') }}</h2>

            <div class="mt-3 space-y-2">
                @forelse ($attentionItems as $item)
                    <div class="flex items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['source'] }}</p>
                        </div>
                        <span class="shrink-0 text-lg font-semibold {{ $item['tone'] === 'danger' ? 'text-red-600 dark:text-red-400' : 'text-amber-600 dark:text-amber-300' }}">{{ $item['value'] }}</span>
                    </div>
                @empty
                    <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                        {{ __('No open risk alerts. Greplio will flag reviews that may need attention.') }}
                    </p>
                @endforelse
            </div>

            <a href="{{ \App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource::getUrl('index') }}" class="mt-3 inline-flex text-sm font-medium text-teal-700 hover:text-teal-800 dark:text-teal-300 dark:hover:text-teal-200">
                {{ __('View all alerts') }}
            </a>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
