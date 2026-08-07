<div class="rounded-lg border border-indigo-200 bg-indigo-50/50 px-5 py-4 dark:border-indigo-500/20 dark:bg-indigo-500/10">
    <h3 class="text-sm font-semibold text-indigo-800 dark:text-indigo-300">{{ __('How to use this page') }}</h3>
    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
        {{ __('Find local events your business can mention in Google posts. Greplio never publishes automatically.') }}
    </p>
    <div class="mt-3 grid gap-2 sm:grid-cols-3">
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-green-100 text-xs font-bold text-green-700 dark:bg-green-500/20 dark:text-green-400">1</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Use this') }}</strong> — {{ __('good fit for this business. Generate a draft and review it.') }}
            </p>
        </div>
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-amber-100 text-xs font-bold text-amber-700 dark:bg-amber-500/20 dark:text-amber-400">2</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Check first') }}</strong> — {{ __('open the source and confirm the event before generating.') }}
            </p>
        </div>
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-gray-200 text-xs font-bold text-gray-600 dark:bg-gray-600 dark:text-gray-300">3</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Skip hidden') }}</strong> — {{ __('outdated, duplicate, too generic, or not a good fit.') }}
            </p>
        </div>
    </div>
    <p class="mt-3 text-xs text-gray-500 dark:text-gray-500">
        {{ __('Safety note: Always review the draft before publishing. Keep posts factual and relevant to your business.') }}
    </p>
</div>
