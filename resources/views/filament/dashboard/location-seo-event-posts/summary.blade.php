<div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
    <div class="flex items-center gap-3 rounded-lg border border-green-200 bg-green-50 px-3 py-2 dark:border-green-500/20 dark:bg-green-500/10">
        <span class="text-lg font-semibold tabular-nums text-green-800 dark:text-green-400">{{ $draftReady }}</span>
        <span class="text-xs text-green-600 dark:text-green-500">{{ __('Draft ready') }}</span>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-500/20 dark:bg-amber-500/10">
        <span class="text-lg font-semibold tabular-nums text-amber-800 dark:text-amber-400">{{ $needsReview }}</span>
        <span class="text-xs text-amber-600 dark:text-amber-500">{{ __('Needs review') }}</span>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-500/20 dark:bg-gray-500/10">
        <span class="text-lg font-semibold tabular-nums text-gray-800 dark:text-gray-400">{{ $notSuitable }}</span>
        <span class="text-xs text-gray-600 dark:text-gray-500">{{ __('Not suitable') }}</span>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 dark:border-blue-500/20 dark:bg-blue-500/10">
        <span class="text-lg font-semibold tabular-nums text-blue-800 dark:text-blue-400">{{ $showing }}</span>
        <span class="text-xs text-blue-600 dark:text-blue-500">{{ __('Showing') }}</span>
    </div>
</div>
