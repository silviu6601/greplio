{{--
    Step 33B — the customer-facing report detail, productionizing the Step33A
    vNext contract. Deterministic sections always render; the stored executive
    summary (when present) is shown as separate statements, never one paragraph.

    Audit-only material stays behind "Measurement details".
--}}
@php
    $report = $this->executiveReport();
    $meta = $report['meta'] ?? [];
    $attention = (array) ($report['B_needs_your_attention'] ?? []);
    $outcomes = (array) ($report['E_outcomes'] ?? []);
@endphp

<div class="space-y-5">
    {{-- HEADER --}}
    <div>
        <div class="flex flex-wrap items-center gap-2">
            <x-filament::badge color="primary">{{ $meta['type_label'] ?? __('Report') }}</x-filament::badge>
            <x-filament::badge color="gray">{{ $meta['origin_label'] ?? '' }}</x-filament::badge>
            @if ($meta['canonical'] ?? false)
                <x-filament::badge color="success">{{ __('Canonical period') }}</x-filament::badge>
            @endif
        </div>
        <h2 class="mt-2 text-lg font-semibold text-gray-950 dark:text-white">
            {{ ($report['period']['start'] ?? '') }} – {{ ($report['period']['end'] ?? '') }}
        </h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ $meta['scope_label'] ?? __('All locations') }} · {{ $report['scope']['location_count'] ?? 0 }} {{ __('locations') }}
        </p>
    </div>

    {{-- EXECUTIVE SUMMARY --}}
    <x-filament::section :heading="__('Executive summary')" compact>
        <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-200">
            @foreach (array_slice((array) ($report['A_executive_summary'] ?? []), 0, 3) as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    </x-filament::section>

    {{-- NEEDS YOUR ATTENTION --}}
    <x-filament::section :heading="__('Needs your attention')" compact>
        @if (($attention['items'] ?? []) === [])
            <p class="text-sm text-emerald-700 dark:text-emerald-300">{{ __('Nothing needs your attention right now.') }}</p>
        @else
            <div class="space-y-2">
                @foreach ((array) ($report['attention_groups'] ?? []) as $group)
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="text-sm text-gray-700 dark:text-gray-200">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $group['title'] }}</span>
                            · {{ $group['count'] }}
                            @if (($group['locations'] ?? []) !== [])
                                · {{ implode(' · ', array_slice($group['locations'], 0, 3)) }}
                            @endif
                        </p>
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
    </x-filament::section>

    {{-- WHAT CHANGED --}}
    <x-filament::section :heading="__('What changed')" compact>
        @php $changed = array_slice((array) ($report['C_what_changed'] ?? []), 0, 6); @endphp
        @if ($changed === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No material change to compare for this period yet.') }}</p>
        @else
            <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-200">
                @foreach ($changed as $fact)
                    <li>{{ $fact['statement'] }}</li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    {{-- WHAT GREPLIO DID --}}
    <x-filament::section :heading="__('What Greplio did')" compact>
        @php $handled = (array) ($report['D_what_greplio_did'] ?? []); @endphp
        <ul class="space-y-1.5 text-sm text-gray-700 dark:text-gray-200">
            @foreach (array_slice((array) ($handled['completed'] ?? []), 0, 5) as $item)
                <li class="flex gap-2">
                    <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <span>{{ $item }}</span>
                </li>
            @endforeach
            @foreach (array_slice((array) ($handled['prepared_waiting_for_approval'] ?? []), 0, 4) as $item)
                <li class="flex gap-2">
                    <x-filament::icon icon="heroicon-m-clock" class="mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
                    <span>{{ $item }}</span>
                </li>
            @endforeach
        </ul>
    </x-filament::section>

    {{-- OBSERVED OUTCOMES --}}
    <x-filament::section :heading="__('Observed outcomes')" compact>
        <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-200">
            @foreach ((array) ($outcomes['observed_change'] ?? []) as $line)
                <li>{{ $line }}</li>
            @endforeach
            @foreach ((array) ($outcomes['too_early_to_judge'] ?? []) as $line)
                <li class="text-gray-500 dark:text-gray-400">{{ __('Too early to judge') }}: {{ $line }}</li>
            @endforeach
        </ul>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $outcomes['statement'] ?? '' }}</p>
    </x-filament::section>

    {{-- BY LOCATION --}}
    @if (($report['scope']['location_count'] ?? 0) > 1)
        <x-filament::section :heading="__('By location')" compact>
            <div class="divide-y divide-gray-100 dark:divide-white/10">
                @foreach (collect($report['locations'] ?? [])->sortBy(fn (array $row): int => match ($row['status']) {
                    'NEEDS_YOU' => 0,
                    'WATCHING' => 1,
                    default => 2,
                })->values() as $row)
                    <div class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div>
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

    {{-- WHAT HAPPENS NEXT --}}
    <x-filament::section :heading="__('What happens next')" compact>
        <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-200">
            @foreach ((array) ($report['G_what_happens_next'] ?? []) as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    </x-filament::section>

    {{-- Audit-only detail stays collapsed --}}
    <x-filament::section collapsible collapsed :heading="__('Measurement details')" compact>
        @php $packet = (array) ($report['packet'] ?? []); @endphp
        <div class="space-y-3 text-sm text-gray-700 dark:text-gray-200">
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('Where these numbers come from:') }}
            </p>
            <ul class="list-disc space-y-1 pl-5 text-xs">
                @foreach ((array) ($packet['provenance'] ?? []) as $key => $value)
                    <li><span class="font-medium">{{ $key }}</span>: {{ $value }}</li>
                @endforeach
            </ul>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('Facts recorded for this period') }}: {{ count((array) ($packet['facts'] ?? [])) }}
            </p>
        </div>
    </x-filament::section>
</div>
