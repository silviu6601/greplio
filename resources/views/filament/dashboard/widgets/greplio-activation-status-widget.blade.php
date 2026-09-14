@php $activation = $this->activation(); @endphp

<div>
@if ($activation !== null)
    @php
        $summary = $activation['summary'];
        $location = $activation['location'];
        $allRequiredDone = collect($summary['required'])->every(fn (array $step): bool => $step['done'] === true);
        $showGoLive = $allRequiredDone && ! $activation['tenant_live'];
        $ctaLabel = $showGoLive ? __('Go live') : ($summary['next_action']['label'] ?? null);
        $ctaUrl = $showGoLive ? $activation['locations_url'] : ($summary['next_action']['url'] ?? null);
    @endphp
    <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:border-gray-800 dark:bg-gray-900 dark:ring-white/10" data-greplio-activation-card>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-teal-700 dark:text-teal-300">{{ __('Activate') }}</p>
                <h2 class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $location->name }}</h2>
                <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                    {{ $summary['label'] }}
                    @if ($summary['reasons'] !== [])
                        · {{ implode(' · ', $summary['reasons']) }}
                    @endif
                </p>
            </div>
            @if ($ctaUrl !== null && $ctaLabel !== null)
                <a
                    href="{{ $ctaUrl }}"
                    class="inline-flex items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400"
                >
                    {{ $ctaLabel }}
                </a>
            @endif
        </div>

        <ul class="mt-4 grid gap-2 sm:grid-cols-2">
            @foreach ($summary['required'] as $step)
                <li class="flex items-center gap-2 text-sm">
                    <span @class([
                        'flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                        'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300' => $step['done'],
                        'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300' => ! $step['done'],
                    ])>{{ $step['done'] ? '✓' : '○' }}</span>
                    <span class="text-gray-700 dark:text-gray-200">{{ $step['label'] }}</span>
                </li>
            @endforeach
        </ul>

        @if ($summary['recommended'] !== [])
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                <span class="font-semibold uppercase tracking-wide">{{ __('Recommended') }}:</span>
                {{ $summary['recommended'][0]['label'] }}
            </p>
        @endif
    </div>
@endif
</div>
