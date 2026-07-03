@php
    $reviewTextClasses = $reviewTextMuted
        ? 'rounded-xl bg-gray-50 px-4 py-3 text-sm text-gray-500 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10'
        : 'rounded-xl bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-100 dark:ring-white/10';
@endphp

<div class="space-y-6">
    <section class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Summary') }}</h3>

        <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($summaryRows as $row)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $row['label'] }}</div>
                    <div class="mt-2">
                        @if (isset($row['badge']))
                            <span class="inline-flex items-center rounded-md px-2 py-1 text-sm font-medium ring-1 ring-inset
                                @class([
                                    'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/30' => $row['badge'] === 'danger',
                                    'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30' => $row['badge'] === 'warning',
                                    'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10' => $row['badge'] === 'gray',
                                ])">
                                {{ $row['value'] }}
                            </span>
                        @else
                            <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $row['value'] }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <section class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Review') }}</h3>
        <div class="{{ $reviewTextClasses }}">
            {!! nl2br(e($reviewText)) !!}
        </div>
    </section>

    <section class="space-y-3">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Issues Detected') }}</h3>

        @if ($issues === [])
            <div class="rounded-xl border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
                {{ __('No issue details are available.') }}
            </div>
        @else
            <div class="space-y-3">
                @foreach ($issues as $issue)
                    <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center rounded-md bg-gray-50 px-2 py-1 text-sm font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10">
                                {{ $issue['category'] }}
                            </span>
                            <span class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                {{ __('Severity') }}: {{ $issue['severity'] }}
                            </span>
                        </div>
                        <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $issue['why'] }}</p>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="grid gap-4 lg:grid-cols-2">
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Suggested Next Action') }}</h3>
            <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $suggestedNextAction ?: '-' }}</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Suggested Reply') }}</h3>
            <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $suggestedReply ?: '-' }}</p>
        </div>
    </section>

    <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Original Review Link') }}</h3>
        <div class="mt-3 text-sm text-gray-600 dark:text-gray-300">
            @if ($originalReviewUrl)
                <a href="{{ $originalReviewUrl }}" target="_blank" rel="noopener noreferrer" class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                    {{ __('Open Original Review') }}
                </a>
            @else
                {{ __('Unavailable') }}
            @endif
        </div>
    </section>
</div>
