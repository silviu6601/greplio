<div class="space-y-4 text-sm">
    <p class="font-semibold text-gray-950 dark:text-white">{{ $review->rating !== null ? $review->rating.' ★' : __('No rating') }}@if ($review->review_created_at) · {{ $review->review_created_at->isoFormat('LL') }}@endif</p>
    <p class="whitespace-pre-line break-words text-gray-700 dark:text-gray-300">{{ $review->text ?: __('Rating only') }}</p>
    @if ($review->owner_reply)
        <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
            <p class="font-semibold text-gray-700 dark:text-gray-200">{{ __('Existing owner reply') }}</p>
            <p class="mt-1 break-words text-gray-600 dark:text-gray-400">{{ $review->owner_reply }}</p>
        </div>
    @endif
    @if ($review->suggested_reply)
        <div class="rounded-lg bg-primary-50 p-3 dark:bg-primary-500/10">
            <p class="font-semibold text-primary-700 dark:text-primary-300">{{ __('Prepared reply') }}</p>
            <p class="mt-1 whitespace-pre-line break-words text-gray-700 dark:text-gray-200">{{ $review->suggested_reply }}</p>
        </div>
    @endif
</div>
