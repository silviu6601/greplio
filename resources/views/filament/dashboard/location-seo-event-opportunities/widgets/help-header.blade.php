<div class="rounded-lg border border-indigo-200 bg-indigo-50/50 px-5 py-4 dark:border-indigo-500/20 dark:bg-indigo-500/10">
    <h3 class="text-sm font-semibold text-indigo-800 dark:text-indigo-300">{{ __('How to use this page') }}</h3>
    <div class="mt-3 grid gap-2 sm:grid-cols-4">
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-green-100 text-xs font-bold text-green-700 dark:bg-green-500/20 dark:text-green-400">1</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Review the draft.') }}</strong>
            </p>
        </div>
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-amber-100 text-xs font-bold text-amber-700 dark:bg-amber-500/20 dark:text-amber-400">2</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Check the source') }}</strong> — {{ __('if the draft needs source verification.') }}
            </p>
        </div>
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-blue-100 text-xs font-bold text-blue-700 dark:bg-blue-500/20 dark:text-blue-400">3</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Copy or regenerate') }}</strong> — {{ __('the draft.') }}
            </p>
        </div>
        <div class="flex gap-2">
            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded bg-red-100 text-xs font-bold text-red-700 dark:bg-red-500/20 dark:text-red-400">4</span>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                <strong class="text-gray-800 dark:text-gray-200">{{ __('Publish manually') }}</strong> — {{ __('in Google Business Profile only after review.') }}
            </p>
        </div>
    </div>
    <p class="mt-3 text-xs text-gray-500 dark:text-gray-500">
        {{ __('Safety note: For source-page drafts, verify event details before publishing. Greplio never auto-posts.') }}
    </p>
</div>
