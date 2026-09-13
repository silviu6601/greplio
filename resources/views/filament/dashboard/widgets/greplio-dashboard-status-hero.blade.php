@php
    $hero = $this->hero();
    $tone = $hero['tone'] ?? 'neutral';
    $toneClasses = match ($tone) {
        'positive' => 'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/30',
        'warning' => 'bg-amber-50 text-amber-900 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30',
        'danger' => 'bg-red-50 text-red-800 ring-red-200 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/30',
        default => 'bg-gray-50 text-gray-700 ring-gray-200 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10',
    };
    $icon = match ($tone) {
        'positive' => 'heroicon-o-check-circle',
        'warning' => 'heroicon-o-exclamation-triangle',
        'danger' => 'heroicon-o-exclamation-circle',
        default => 'heroicon-o-information-circle',
    };
    $cta = $hero['primary_cta'] ?? null;
    $ctaClasses = $tone === 'danger'
        ? 'bg-red-600 text-white hover:bg-red-500 focus-visible:outline-red-600'
        : 'bg-teal-700 text-white hover:bg-teal-600 focus-visible:outline-teal-700 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400';
@endphp

<x-filament-widgets::widget>
    @if (! empty($hero))
        <section
            data-greplio-status-hero
            data-status="{{ $hero['key'] }}"
            aria-labelledby="greplio-status-headline"
            class="rounded-xl border border-gray-200 bg-white p-3.5 shadow-sm sm:p-4 dark:border-gray-800 dark:bg-gray-900"
        >
            <div class="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between lg:gap-4">
                <div class="min-w-0">
                    <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wide ring-1 {{ $toneClasses }}">
                        <x-filament::icon :icon="$icon" class="h-4 w-4" aria-hidden="true" />
                        {{ $hero['label'] }}
                    </span>

                    <h2 id="greplio-status-headline" class="mt-2 text-2xl font-semibold leading-tight text-gray-950 sm:text-3xl dark:text-white">
                        {{ $hero['headline'] }}
                    </h2>

                    @if (filled($hero['detail'] ?? null))
                        <p class="mt-2 max-w-2xl text-sm text-gray-600 dark:text-gray-300">
                            {{ $hero['detail'] }}
                        </p>
                    @endif

                    @if (count($hero['secondary_links'] ?? []) > 0)
                        <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1">
                            @foreach ($hero['secondary_links'] as $link)
                                <a href="{{ $link['url'] }}" class="text-sm font-medium text-teal-700 underline-offset-2 hover:underline dark:text-teal-400">
                                    {{ $link['label'] }}
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div class="flex shrink-0 flex-col items-start gap-3 lg:items-end">
                    @if ($cta !== null)
                        <a
                            href="{{ $cta['url'] }}"
                            data-greplio-primary-cta
                            class="inline-flex items-center gap-2 rounded-lg px-5 py-3 text-base font-semibold shadow-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 {{ $ctaClasses }}"
                        >
                            {{ $cta['label'] }}
                            <x-filament::icon icon="heroicon-o-arrow-right" class="h-5 w-5" aria-hidden="true" />
                        </a>
                    @endif

                    @if (filled($hero['freshness'] ?? null))
                        <p class="text-xs text-gray-500 dark:text-gray-400" data-greplio-freshness>{{ $hero['freshness'] }}</p>
                    @endif
                </div>
            </div>
        </section>
    @endif
</x-filament-widgets::widget>
