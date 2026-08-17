<div class="space-y-4">
    @php
        $healthColor = match ($health['state']) {
            'connected' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20',
            'read_only' => 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-200 dark:ring-sky-400/20',
            default => 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20',
        };
    @endphp
    <div class="flex items-center gap-2">
        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $healthColor }}">
            {{ str($health['state'])->headline() }}
        </span>
    </div>

    <dl class="grid gap-3 sm:grid-cols-2">
        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Business profile / reviews') }}</dt>
            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ str($health['read_state'])->headline() }}</dd>
        </div>
        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Google Business connection') }}</dt>
            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ str($health['google_state'])->headline() }}</dd>
        </div>
        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Posting readiness') }}</dt>
            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $health['posting_ready'] ? __('Ready') : __('Not ready') }}</dd>
        </div>
        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Review-reply readiness') }}</dt>
            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $health['review_reply_ready'] ? __('Ready') : __('Not ready') }}</dd>
        </div>
    </dl>

    <p class="text-xs text-gray-500 dark:text-gray-400">
        {{ __('Google publishing and review replies are separate setup steps. Greplio never publishes automatically.') }}
    </p>

    <div class="flex flex-wrap gap-2">
        @foreach ($actions as $action)
            <a href="{{ $socialAccountsUrl }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-2 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                {{ $action['label'] }}
            </a>
        @endforeach
    </div>
</div>
