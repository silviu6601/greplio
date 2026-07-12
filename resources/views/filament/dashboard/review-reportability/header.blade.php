<div class="space-y-1.5">
    <p>{{ __('Find reviews that may match Google’s report categories.') }}</p>

    <p class="text-xs text-gray-500 dark:text-gray-400">
        {{ __('Default queue: ≤ :threshold stars', ['threshold' => $threshold]) }}
        <span aria-hidden="true">·</span>
        {{ __('Policy source: :source', ['source' => $usesFallbackPolicyPack ? __('Fallback pack') : __('Live cached')]) }}
    </p>

    @if ($usesFallbackPolicyPack)
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Refresh to verify latest Google guidance.') }}</p>
    @endif

    <details class="group text-sm">
        <summary class="w-fit cursor-pointer font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300">
            {{ __('How this works') }}
        </summary>

        <div class="mt-2 max-w-2xl space-y-2 rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300">
            <p>{{ __('Google removes reviews only when they violate policy. Negative, harsh, or disputed reviews are not always removable.') }}</p>

            <p>{{ __('Greplio separates:') }}</p>

            <ul class="list-disc space-y-1 ps-5">
                <li><span class="font-medium">{{ __('Report candidates:') }}</span> {{ __('reviews with explicit evidence that passes a Google category gate.') }}</li>
                <li><span class="font-medium">{{ __('Inspect:') }}</span> {{ __('reviews with a plausible Google category that should be verified before reporting.') }}</li>
                <li><span class="font-medium">{{ __('Not reportable:') }}</span> {{ __('normal feedback, complaints, or opinions without policy evidence.') }}</li>
            </ul>
        </div>
    </details>
</div>
