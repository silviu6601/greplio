{{--
    Step 33B — Greplio's proof-of-value screen.

    Hierarchy: BUSINESS CHANGE → NEEDS YOUR ATTENTION → GREPLIO WORK →
    LOCATIONS → WHAT HAPPENS NEXT → HISTORY / DELIVERY (secondary).

    Every number comes from the Step33A truth contract via ReportViewService.
    Nothing here recomputes business truth, and no AI/provider call is made.
--}}
@php
    use App\Filament\Dashboard\Pages\Reports;
    use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
    use Filament\Facades\Filament;

    $tenant = Filament::getTenant();
    $report = $this->currentPeriodReport();
    $attention = $report['B_needs_your_attention'] ?? ['items' => [], 'empty_message' => null];
    $groups = $report['attention_groups'] ?? [];
    $changed = array_slice((array) ($report['C_what_changed'] ?? []), 0, 5);
    $handled = (array) ($report['D_what_greplio_did'] ?? []);
    $outcomes = (array) ($report['E_outcomes'] ?? []);
    $priorities = (array) ($report['F_location_priorities'] ?? []);
    $next = (array) ($report['G_what_happens_next'] ?? []);
    $metrics = array_slice((array) ($report['metrics'] ?? []), 0, 4);
    $previousReports = $this->previousReports();
    $delivery = $this->deliverySummary();
    $scopeName = $this->locationScope !== 'all' && $this->locationScope !== ''
        ? (Reports::locationOptions()[(int) $this->locationScope] ?? null)
        : null;
@endphp

<x-filament-panels::page>
    <div class="space-y-4">
        {{-- Compact period controls --}}
        <div class="flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-white/10 dark:bg-gray-900">
            <div class="min-w-40">
                <label class="block text-xs font-medium text-gray-500 dark:text-gray-400" for="reports-period-type">{{ __('Period') }}</label>
                <select
                    id="reports-period-type"
                    wire:model.live="periodType"
                    class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                >
                    @foreach (Reports::periodTypeOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="min-w-56">
                <label class="block text-xs font-medium text-gray-500 dark:text-gray-400" for="reports-scope">{{ __('Locations') }}</label>
                <select
                    id="reports-scope"
                    wire:model.live="locationScope"
                    class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                >
                    <option value="all">{{ __('All locations') }}</option>
                    @foreach (Reports::locationOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="text-xs text-gray-500 dark:text-gray-400">
                {{ ($report['period_label'] ?? '') }} · {{ ($report['period']['start'] ?? '') }} – {{ ($report['period']['end'] ?? '') }}
                @if ($scopeName) · {{ $scopeName }} @endif
            </div>
        </div>

        {{-- A. This period --}}
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($metrics as $metric)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $metric['label'] }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $metric['value'] }}</p>
                    @if (($metric['comparison'] ?? null) !== null)
                        <p @class([
                            'mt-0.5 text-xs',
                            'text-emerald-600 dark:text-emerald-400' => $metric['tone'] === 'positive',
                            'text-gray-500 dark:text-gray-400' => $metric['tone'] === 'neutral',
                        ])>{{ $metric['comparison'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>

        {{-- B. Needs your attention --}}
        <div @class([
            'rounded-xl border p-4',
            'border-amber-200 bg-amber-50/60 dark:border-amber-400/20 dark:bg-amber-400/10' => $groups !== [],
            'border-emerald-200 bg-emerald-50/50 dark:border-emerald-400/20 dark:bg-emerald-400/10' => $groups === [],
        ])>
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Needs your attention') }}</h2>

            @if ($groups === [])
                <p class="mt-1 text-sm text-emerald-800 dark:text-emerald-300">{{ __('Nothing needs your attention right now.') }}</p>
            @else
                <div class="mt-3 divide-y divide-amber-200/60 dark:divide-amber-400/20">
                    @foreach ($groups as $group)
                        <div class="flex flex-wrap items-center justify-between gap-3 py-2.5">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-950 dark:text-white">
                                    {{ trans_choice('{1} :count :title|[2,*] :count :title', $group['count'], ['count' => $group['count'], 'title' => strtolower((string) $group['title'])]) }}
                                </p>
                                @if ($group['locations'] !== [])
                                    <p class="text-xs text-amber-800/80 dark:text-amber-200/80">{{ implode(' · ', array_slice($group['locations'], 0, 3)) }}</p>
                                @endif
                            </div>
                            <x-filament::button
                                tag="a"
                                size="sm"
                                color="gray"
                                href="{{ \App\Filament\Dashboard\Pages\Reports::attentionUrl($group['cta_target']) }}"
                            >
                                {{ $group['cta_label'] }}
                            </x-filament::button>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- C. What changed --}}
        @if ($changed !== [])
            <x-filament::section :heading="__('What changed')" compact>
                <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                    @foreach ($changed as $fact)
                        <li class="flex gap-2">
                            <span class="text-gray-400">•</span>
                            <span>{{ $fact['statement'] }}</span>
                            @if (! empty($fact['location_id']))
                                <x-filament::link
                                    :href="WeeklyReportResource::getUrl(tenant: $tenant)"
                                    class="text-xs"
                                >{{ __('Details') }}</x-filament::link>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        {{-- D. Greplio handled --}}
        <x-filament::section :heading="__('Greplio handled')" compact>
            <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-200">
                @foreach (array_slice((array) ($handled['completed'] ?? []), 0, 4) as $item)
                    <li class="flex gap-2">
                        <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                        <span>{{ $item }}</span>
                    </li>
                @endforeach
                @foreach (array_slice((array) ($handled['prepared_waiting_for_approval'] ?? []), 0, 3) as $item)
                    <li class="flex gap-2">
                        <x-filament::icon icon="heroicon-m-clock" class="mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
                        <span>{{ $item }}</span>
                    </li>
                @endforeach
            </ul>

            @if (($outcomes['observed_change'] ?? []) !== [])
                <div class="mt-4 border-t border-gray-100 pt-3 dark:border-white/10">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Observed outcomes') }}</p>
                    <ul class="mt-1.5 space-y-1 text-sm text-gray-700 dark:text-gray-200">
                        @foreach (array_slice((array) $outcomes['observed_change'], 0, 3) as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $outcomes['statement'] ?? '' }}</p>
                </div>
            @endif
        </x-filament::section>

        {{-- E. Locations --}}
        @if (($report['scope']['location_count'] ?? 0) > 1)
            <x-filament::section :heading="__('Locations')" compact>
                @php
                    $rows = collect($report['locations'] ?? [])->sortBy(fn (array $row): int => match ($row['status']) {
                        'NEEDS_YOU' => 0,
                        'WATCHING' => 1,
                        default => 2,
                    })->values();
                @endphp

                <div class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($rows as $row)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $row['location_name'] }}</p>
                                @if ($row['status'] !== 'HEALTHY')
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ $row['open_issues'] > 0
                                            ? trans_choice('{1} recurring customer issue|[2,*] :count recurring customer issues', $row['open_issues'], ['count' => $row['open_issues']])
                                            : __('Review activity is quieter than the previous period') }}
                                    </p>
                                @endif
                            </div>
                            <x-filament::badge :color="match ($row['status']) {
                                'NEEDS_YOU' => 'warning',
                                'WATCHING' => 'info',
                                default => 'success',
                            }">
                                {{ match ($row['status']) {
                                    'NEEDS_YOU' => __('Needs attention'),
                                    'WATCHING' => __('Watching'),
                                    default => __('Healthy'),
                                } }}
                            </x-filament::badge>
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        {{-- F. What happens next --}}
        @if ($next !== [])
            <div class="rounded-xl border border-gray-200 bg-white p-4 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
                <span class="font-medium text-gray-950 dark:text-white">{{ __('What happens next') }}:</span>
                {{ implode(' ', array_slice($next, 0, 2)) }}
            </div>
        @endif

        {{-- Previous reports (secondary) --}}
        <x-filament::section :heading="__('Previous reports')" compact>
            @if ($previousReports === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No previous reports yet.') }}</p>
            @else
                <div class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($previousReports as $row)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-950 dark:text-white">
                                    {{ $row['type_label'] }}
                                    <span class="font-normal text-gray-500 dark:text-gray-400">· {{ $row['period'] }} · {{ $row['scope'] }}</span>
                                </p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ $row['origin_label'] }} · {{ $row['delivery_label'] }}
                                </p>
                            </div>
                            <x-filament::link :href="WeeklyReportResource::getUrl('view', ['record' => $row['id']], tenant: $tenant)">
                                {{ __('Open') }}
                            </x-filament::link>
                        </div>
                    @endforeach
                </div>

                <div class="mt-3">
                    <x-filament::link :href="WeeklyReportResource::getUrl(tenant: $tenant)">
                        {{ __('View report history →') }}
                    </x-filament::link>
                </div>
            @endif
        </x-filament::section>

        {{-- Report delivery (compact) --}}
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-white/10 dark:bg-gray-900">
            <div>
                <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Report delivery') }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Weekly') }} · {{ $delivery['weekly'] }} · {{ __('Monthly') }} · {{ $delivery['monthly'] }} · {{ $delivery['recipients'] }}
                </p>
            </div>
            <x-filament::button size="sm" color="gray" wire:click="mountAction('automaticReport')">
                {{ __('Manage') }}
            </x-filament::button>
        </div>
    </div>
</x-filament-panels::page>
