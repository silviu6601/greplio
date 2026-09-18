@if ($pending > 0)
    <div class="mb-4 flex items-start gap-2 rounded-lg border border-gray-950/10 bg-gray-50 px-3 py-2 text-sm text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">
        <x-heroicon-o-clock class="mt-0.5 h-4 w-4 shrink-0 text-gray-400" />
        <p>
            {{ trans_choice(
                '{1} Greplio is refreshing the plan for :count location.|[2,*] Greplio is refreshing the plans for :count locations.',
                $pending,
                ['count' => $pending],
            ) }}
            {{ __('Their issues appear here as soon as the latest Google profile data is checked.') }}
        </p>
    </div>
@endif
