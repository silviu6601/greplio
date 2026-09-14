@php
    use App\Filament\Dashboard\Pages\Reports;
    use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;

    $latest = $this->latestReport();
    $brief = $this->brief();
    $outcomes = $this->outcomes();
    $hq = $this->hqIntelligence();
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Latest --}}
        <x-filament::section :heading="__('Latest')">
            @if ($latest !== null)
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-filament::badge color="primary">{{ Reports::reportTypeLabel((string) $latest->period_type) }}</x-filament::badge>
                        <span class="text-sm text-gray-500 dark:text-gray-400">
                            {{ $latest->period_start?->toDateString() }} – {{ $latest->period_end?->toDateString() }}
                            · {{ __(str((string) $latest->location_scope)->headline()->toString()) }}
                            · {{ $latest->generated_at?->diffForHumans() }}
                        </span>
                    </div>
                    @if (filled($latest->summary_text))
                        <p class="text-sm text-gray-700 dark:text-gray-200">{{ $latest->summary_text }}</p>
                    @endif
                    <x-filament::button
                        tag="a"
                        :href="WeeklyReportResource::getUrl('view', ['record' => $latest], tenant: \Filament\Facades\Filament::getTenant())"
                        color="gray"
                        size="sm"
                    >
                        {{ __('Open report') }}
                    </x-filament::button>
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('No report yet. Greplio generates reports automatically, or you can generate one now.') }}
                </p>
            @endif
        </x-filament::section>

        {{-- What changed / what Greplio prepared (canonical weekly brief) --}}
        @if (($brief['what_changed'] ?? []) !== [] || ($brief['what_greplio_prepared'] ?? []) !== [])
            <x-filament::section :heading="__('What changed')">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What changed') }}</p>
                        <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-200">
                            @foreach (($brief['what_changed'] ?? []) as $row)
                                <li>{{ $row['label'] }}: <span class="font-semibold">{{ $row['value'] }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What Greplio prepared') }}</p>
                        <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-200">
                            @foreach (($brief['what_greplio_prepared'] ?? []) as $row)
                                <li>{{ $row['label'] }}: <span class="font-semibold">{{ $row['value'] }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </x-filament::section>
        @endif

        {{-- Outcomes --}}
        @if ($outcomes !== null && ! ($outcomes['empty'] ?? true))
            <x-filament::section :heading="__('Outcomes')" :description="__('Recurring issues, growth signals and what changed after actions.')">
                <div class="space-y-3 text-sm">
                    @if (($outcomes['active_issues'] ?? []) !== [])
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Recurring issues') }}</p>
                            <ul class="mt-1 space-y-1 text-gray-700 dark:text-gray-200">
                                @foreach (array_slice($outcomes['active_issues'], 0, 5) as $issue)
                                    <li>{{ $issue['title'] ?? $issue['issue_type'] ?? __('Issue') }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @if (($outcomes['review_growth']['locations'] ?? []) !== [])
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Review growth') }}</p>
                            <ul class="mt-1 space-y-1 text-gray-700 dark:text-gray-200">
                                @foreach (array_slice($outcomes['review_growth']['locations'], 0, 5) as $row)
                                    <li>{{ $row['location_name'] ?? '' }} · {{ $row['signals']['reviews_last_30d'] ?? 0 }} {{ __('reviews in 30 days') }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </x-filament::section>
        @endif

        {{-- Multi-location / HQ --}}
        @if ($hq !== null)
            <x-filament::section :heading="__('Multi-location')" :description="__('Portfolio priorities across your locations.')">
                @if (($hq['priorities'] ?? []) !== [])
                    <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-200">
                        @foreach (array_slice($hq['priorities'], 0, 5) as $priority)
                            <li>{{ $priority['title'] ?? '' }} @if (! empty($priority['location_name'])) · {{ $priority['location_name'] }} @endif</li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No location currently needs HQ attention.') }}</p>
                @endif
            </x-filament::section>
        @endif

        {{-- History --}}
        <x-filament::section :heading="__('History')" :description="__('Every report Greplio generated for this workspace.')">
            @php $history = $this->history(); @endphp
            @if ($history->isNotEmpty())
                <div class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($history as $report)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-950 dark:text-white">
                                    {{ Reports::reportTypeLabel((string) $report->period_type) }}
                                    <span class="font-normal text-gray-500 dark:text-gray-400">
                                        · {{ $report->period_start?->toDateString() }} – {{ $report->period_end?->toDateString() }}
                                    </span>
                                </p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $report->generated_at?->diffForHumans() }}
                                </p>
                            </div>
                            <x-filament::link :href="WeeklyReportResource::getUrl('view', ['record' => $report], tenant: \Filament\Facades\Filament::getTenant())">
                                {{ __('Open') }}
                            </x-filament::link>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No reports yet.') }}</p>
            @endif
        </x-filament::section>

        {{-- Automatic reports --}}
        <x-filament::section
            :heading="__('Automatic reports')"
            :description="__('Choose what Greplio sends automatically, for which locations, when, and to whom.')"
        >
            @php $schedules = $this->automaticReports(); @endphp

            @if ($schedules->isEmpty())
                <p class="text-sm text-gray-700 dark:text-gray-200">
                    {{ __('Greplio currently sends the standard weekly and monthly reports automatically. Add an automatic report to customize delivery.') }}
                </p>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('If you disable or delete every automatic report, the standard weekly and monthly delivery resumes automatically.') }}
                </p>
            @else
                <div class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($schedules as $schedule)
                        <div class="flex flex-wrap items-start justify-between gap-3 py-3">
                            <div class="min-w-0 space-y-1">
                                <p class="text-sm font-medium text-gray-950 dark:text-white">
                                    {{ $schedule['report'] }}
                                    <x-filament::badge :color="$schedule['enabled'] ? 'success' : 'gray'" class="ml-2">
                                        {{ $schedule['enabled'] ? __('Enabled') : __('Disabled') }}
                                    </x-filament::badge>
                                </p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $schedule['scope'] }} · {{ $schedule['when'] }} ·
                                    {{ trans_choice(':count recipient|:count recipients', $schedule['recipients'], ['count' => $schedule['recipients']]) }}
                                </p>
                                @if ($schedule['enabled'] && $schedule['next'] !== null)
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ __('Next delivery') }}: {{ $schedule['next'] }}
                                    </p>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::button size="sm" color="gray" wire:click="startEdit({{ $schedule['id'] }})">
                                    {{ __('Edit') }}
                                </x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="toggleSchedule({{ $schedule['id'] }})">
                                    {{ $schedule['enabled'] ? __('Disable') : __('Enable') }}
                                </x-filament::button>
                                <x-filament::button
                                    size="sm"
                                    color="danger"
                                    wire:click="deleteSchedule({{ $schedule['id'] }})"
                                    wire:confirm="{{ __('Delete this automatic report?') }}"
                                >
                                    {{ __('Delete') }}
                                </x-filament::button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        {{-- Delivery defaults --}}
        <x-filament::section
            :heading="__('Delivery defaults')"
            :description="__('Who receives reports when you have not configured an automatic report.')"
        >
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ __('The standard weekly report goes out every Monday and the monthly review on the first day of each month, in your business timezone.') }}
            </p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Choose who receives reports with the “Receives reports” setting on a person’s location access, under Members.') }}
            </p>
        </x-filament::section>
    </div>
</x-filament-panels::page>
