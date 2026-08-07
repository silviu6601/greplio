<div class="space-y-3">
    @if(!$run)
        <p class="text-sm text-gray-500">{{ __('No setup sync has run yet.') }}</p>
        <p class="text-xs text-gray-400">{{ __('Sync will start automatically after a Google identity is added, or you can start it manually.') }}</p>
    @else
        <div class="flex items-center gap-2">
            <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold
                @if($run->status === 'dispatched') bg-green-100 text-green-700
                @elseif($run->status === 'blocked') bg-red-100 text-red-700
                @elseif($run->status === 'duplicate_skipped') bg-amber-100 text-amber-700
                @else bg-gray-100 text-gray-700 @endif
            ">{{ str($run->status)->replace('_', ' ')->headline() }}</span>
            <span class="text-xs text-gray-500">{{ $run->created_at->diffForHumans() }}</span>
        </div>
        <div class="grid grid-cols-2 gap-2 text-sm">
            <div><span class="text-gray-500">{{ __('Trigger') }}:</span> {{ str($run->trigger_source)->replace('_', ' ')->headline() }}</div>
            <div><span class="text-gray-500">{{ __('Dispatched') }}:</span> {{ $run->dispatched_count }}</div>
            <div><span class="text-gray-500">{{ __('Skipped') }}:</span> {{ $run->skipped_count }}</div>
            <div><span class="text-gray-500">{{ __('Duplicates') }}:</span> {{ $run->duplicate_skipped_count }}</div>
        </div>
    @endif
</div>
