<div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-red-100 text-red-600 dark:bg-red-500/20 dark:text-red-400">
            <x-heroicon-o-exclamation-triangle class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $criticalFixes }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Critical fixes') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-green-100 text-green-600 dark:bg-green-500/20 dark:text-green-400">
            <x-heroicon-o-pencil-square class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $readyToPublish }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Drafts ready') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-amber-100 text-amber-600 dark:bg-amber-500/20 dark:text-amber-400">
            <x-heroicon-o-eye class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $needsVerification }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Verify first') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-blue-100 text-blue-600 dark:bg-blue-500/20 dark:text-blue-400">
            <x-heroicon-o-check-circle class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $completed }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Completed') }}</p>
        </div>
    </div>
</div>
@if ($totalActive === 0 && $completed === 0)
    <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('Nothing in the queue yet. Suggestions appear after profile data is synced.') }}</p>
@endif
