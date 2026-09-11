@php
    $state = $this->successState();
    $demo = (bool) ($state['demo'] ?? false);
    $window = $state['lifecycle']['window_label'] ?? null;
    $priority = $state['what_happens_next'] ?? null;
    $summaryUrl = $this->summaryUrl();
    $monthlyReviewUrl = $this->monthlyReviewUrl();
    $monthlyReviewLabel = $this->monthlyReviewLabel();
@endphp

<x-filament-widgets::widget>
    @if (! empty($state))
        <x-filament::section>
            <div data-greplio-customer-success>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">
                        {{ $demo ? __('Your sample Greplio summary') : __('Since Greplio went live') }}
                    </h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        @if ($demo)
                            {{ __('Sample data showing the weekly and first-month summaries Greplio keeps for you.') }}
                        @else
                            {{ $window !== null ? __('Lifecycle: :window', ['window' => $window]) : __('Customer success summary') }}
                        @endif
                    </p>
                </div>
                @if ($summaryUrl !== null)
                    <a href="{{ $summaryUrl }}" class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-3 py-2 text-sm font-medium text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                        {{ __('Open your summary') }}
                        <x-filament::icon icon="heroicon-o-arrow-right" class="h-4 w-4" />
                    </a>
                @endif
            </div>

            <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @if (count($state['what_changed'] ?? []) > 0)
                    <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                        <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What changed') }}</p>
                        <div class="mt-1 space-y-0.5">
                            @foreach ($state['what_changed'] as $row)
                                <p class="text-sm text-gray-800 dark:text-gray-200">
                                    <span class="font-semibold">{{ $row['value'] }}</span> {{ $row['label'] }}
                                </p>
                            @endforeach
                        </div>
                    </div>
                @endif
                @if (count($state['what_greplio_prepared'] ?? []) > 0)
                    <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                        <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What Greplio did') }}</p>
                        <div class="mt-1 space-y-0.5">
                            @foreach (array_slice($state['what_greplio_prepared'], 0, 4) as $row)
                                <p class="text-sm text-gray-800 dark:text-gray-200">
                                    <span class="font-semibold">{{ $row['value'] }}</span> {{ $row['label'] }}
                                </p>
                            @endforeach
                        </div>
                    </div>
                @endif
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Needs you') }}</p>
                    <p class="mt-1 text-sm font-medium text-gray-900 dark:text-white">
                        {{ $priority['title'] ?? ($demo ? __('Sample: approve a reply to a critical review') : __('Nothing needs you right now')) }}
                    </p>
                    @if (count($state['stale_approvals'] ?? []) > 0)
                        <p class="mt-1 text-xs text-orange-700 dark:text-orange-400">
                            {{ __(':count item(s) have been waiting a while.', ['count' => count($state['stale_approvals'])]) }}
                        </p>
                    @endif
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Greplio operational health') }}</p>
                    @if (($state['operational_health']['ok'] ?? false) || empty($state['operational_health']['attention_items'] ?? []))
                        <p class="mt-1 text-sm font-medium text-emerald-700 dark:text-emerald-400">{{ __('Monitoring normally') }}</p>
                    @else
                        <p class="mt-1 text-sm font-medium text-orange-700 dark:text-orange-400">
                            {{ __(':count operational item(s) need attention', ['count' => count($state['operational_health']['attention_items'] ?? [])]) }}
                        </p>
                    @endif
                    @if ($demo)
                        <p class="mt-1 text-xs text-amber-700 dark:text-amber-400">{{ __('SAMPLE DATA') }}</p>
                    @endif
                </div>
            </div>

            @if ($monthlyReviewUrl !== null)
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-teal-50 px-3 py-2 ring-1 ring-teal-600/10 dark:bg-teal-500/10" data-greplio-monthly-review-cta>
                    <p class="text-sm font-medium text-teal-900 dark:text-teal-200">
                        {{ $monthlyReviewLabel !== null ? __('Your :period Greplio review is ready', ['period' => $monthlyReviewLabel]) : __('Your monthly Greplio review is ready') }}
                    </p>
                    <a href="{{ $monthlyReviewUrl }}" class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                        {{ __('Open monthly review') }}
                        <x-filament::icon icon="heroicon-o-arrow-right" class="h-4 w-4" />
                    </a>
                </div>
            @endif
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
