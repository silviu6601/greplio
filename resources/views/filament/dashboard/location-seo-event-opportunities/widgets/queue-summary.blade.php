<div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
    <div class="flex items-center gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 dark:border-green-500/20 dark:bg-green-500/10">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-green-100 text-green-600">
            <x-heroicon-o-sparkles class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums text-green-800 dark:text-green-400">{{ $readyEvents }}</p>
            <p class="text-xs text-green-600 dark:text-green-500">{{ __('Ready events') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 dark:border-amber-500/20 dark:bg-amber-500/10">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-amber-100 text-amber-600">
            <x-heroicon-o-document-text class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums text-amber-800 dark:text-amber-400">{{ $reviewDrafts }}</p>
            <p class="text-xs text-amber-600 dark:text-amber-500">{{ __('Drafts to review') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-500/20 dark:bg-red-500/10">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-red-100 text-red-600">
            <x-heroicon-o-exclamation-triangle class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums text-red-800 dark:text-red-400">{{ $draftsNeedingSourceCheck ?? 0 }}</p>
            <p class="text-xs text-red-600 dark:text-red-500">{{ __('Drafts needing source check') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 dark:border-blue-500/20 dark:bg-blue-500/10">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-blue-100 text-blue-600">
            <x-heroicon-o-magnifying-glass class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums text-blue-800 dark:text-blue-400">{{ $canGenerateDraft ?? 0 }}</p>
            <p class="text-xs text-blue-600 dark:text-blue-500">{{ __('Can generate draft') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-500/20 dark:bg-gray-500/10">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-gray-100 text-gray-600">
            <x-heroicon-o-eye-slash class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums text-gray-800 dark:text-gray-400">{{ $hidden }}</p>
            <p class="text-xs text-gray-600 dark:text-gray-500">{{ __('Hidden') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-3 rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-3 dark:border-indigo-500/20 dark:bg-indigo-500/10">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-indigo-100 text-indigo-600">
            <x-heroicon-o-queue-list class="h-4 w-4" />
        </span>
        <div>
            <p class="text-lg font-semibold tabular-nums text-indigo-800 dark:text-indigo-400">{{ $actionQueue }}</p>
            <p class="text-xs text-indigo-600 dark:text-indigo-500">{{ __('Showing') }}</p>
        </div>
    </div>
</div>
<p class="mt-1 text-xs text-gray-400 dark:text-gray-500">
    {{ __('Showing :count in Action queue. Use Can generate draft for research pages.', ['count' => $actionQueue]) }}
</p>
