@php
    /** @var array $summary */
    $statusColor = match ($summary['color']) {
        'success' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-400/20',
        'warning' => 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-400/20',
        'danger' => 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-500/10 dark:text-rose-300 dark:ring-rose-400/20',
        'info' => 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-400/20',
        default => 'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10',
    };
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3">
        <span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold ring-1 {{ $statusColor }}">
            {{ $summary['label'] }}
        </span>
        @if ($summary['reasons'] !== [])
            <span class="text-sm text-gray-600 dark:text-gray-300">
                {{ implode(' · ', $summary['reasons']) }}
            </span>
        @else
            <span class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('This location is set up and monitored.') }}
            </span>
        @endif
    </div>

    <ol class="grid gap-2 sm:grid-cols-2">
        @foreach ($summary['required'] as $step)
            <li class="flex items-start gap-3 rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-gray-900">
                <span @class([
                    'mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs font-semibold',
                    'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300' => $step['done'],
                    'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300' => ! $step['done'],
                ])>
                    {{ $step['done'] ? '✓' : '○' }}
                </span>
                <div class="min-w-0">
                    <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $step['label'] }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $step['message'] }}</p>
                    @if (! $step['done'] && filled($step['action_url']))
                        <a
                            href="{{ $step['action_url'] }}"
                            class="fi-color-primary mt-1 inline-flex text-xs font-semibold text-custom-600 underline-offset-2 hover:underline dark:text-custom-400"
                        >
                            {{ $step['action_label'] }}
                        </a>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>

    @if ($summary['recommended'] !== [])
        <div class="rounded-lg border border-dashed border-gray-300 bg-gray-50 p-3 dark:border-gray-700 dark:bg-white/5">
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Recommended') }}</p>
            @foreach ($summary['recommended'] as $step)
                <p class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $step['label'] }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $step['message'] }}</p>
                @if (filled($step['action_url']))
                    <a
                        href="{{ $step['action_url'] }}"
                        class="fi-color-primary mt-1 inline-flex text-xs font-semibold text-custom-600 underline-offset-2 hover:underline dark:text-custom-400"
                    >
                        {{ $step['action_label'] }}
                    </a>
                @endif
            @endforeach
        </div>
    @endif

    <div class="grid gap-3 sm:grid-cols-2">
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Responsible person') }}</p>
            @forelse ($summary['responsible_people'] as $person)
                <p class="mt-1 text-sm text-gray-950 dark:text-white">
                    {{ $person['name'] }}
                    @if ($person['primary'])
                        <span class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ __('Primary') }}</span>
                    @endif
                </p>
            @empty
                <p class="mt-1 text-sm text-amber-700 dark:text-amber-300">{{ __('Not set') }}</p>
            @endforelse
            @if (filled($manage_access_url ?? null))
                <a href="{{ $manage_access_url }}" class="fi-color-primary mt-2 inline-flex text-xs font-semibold text-custom-600 underline-offset-2 hover:underline dark:text-custom-400">
                    {{ __('Manage responsible people') }}
                </a>
            @endif
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Google connection') }}</p>
            <p class="mt-1 text-sm text-gray-950 dark:text-white">
                {{ $summary['google_connected'] ? __('Connected') : __('Not connected yet') }}
            </p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ $summary['google_connected']
                    ? __('Greplio can publish approved replies and posts for this location.')
                    : __('Connect Google so Greplio can publish approved replies and posts.') }}
            </p>
        </div>
    </div>
</div>
