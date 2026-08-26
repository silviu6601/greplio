<div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-indigo-100 text-indigo-600 dark:bg-indigo-500/20 dark:text-indigo-400">
            <x-heroicon-o-queue-list class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $best }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Best suggestions') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-green-100 text-green-600 dark:bg-green-500/20 dark:text-green-400">
            <x-heroicon-o-pencil-square class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $postIdeas }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Ready for a post') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-amber-100 text-amber-600 dark:bg-amber-500/20 dark:text-amber-400">
            <x-heroicon-o-eye class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $verifyFirst }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Verify first') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-blue-100 text-blue-600 dark:bg-blue-500/20 dark:text-blue-400">
            <x-heroicon-o-sparkles class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums leading-tight text-gray-950 dark:text-white">{{ $profileImprovements }}</p>
            <p class="text-xs leading-tight text-gray-500 dark:text-gray-400">{{ __('Profile improvements') }}</p>
        </div>
    </div>
</div>
