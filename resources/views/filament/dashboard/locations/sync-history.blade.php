<div class="space-y-3">
    @if($runs->isEmpty())
        <p class="text-sm text-gray-500">{{ __('No sync history yet.') }}</p>
    @else
        @foreach($runs as $run)
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-gray-500">{{ $run->created_at->diffForHumans() }}</span>
                    <span class="rounded px-2 py-0.5 text-xs font-medium
                        @if($run->status === 'dispatched') bg-green-100 text-green-700
                        @elseif($run->status === 'blocked') bg-red-100 text-red-700
                        @elseif($run->status === 'duplicate_skipped') bg-amber-100 text-amber-700
                        @else bg-gray-100 text-gray-700 @endif
                    ">{{ str($run->status)->replace('_', ' ')->headline() }}</span>
                </div>
                <p class="mt-1 text-xs text-gray-600">
                    {{ str($run->trigger_source)->replace('_', ' ')->headline() }}
                    · {{ __('Dispatched: :c', ['c' => $run->dispatched_count]) }}
                    · {{ __('Skipped: :c', ['c' => $run->skipped_count]) }}
                    @if($run->duplicate_skipped_count > 0)
                        · {{ __('Duplicates: :c', ['c' => $run->duplicate_skipped_count]) }}
                    @endif
                </p>
            </div>
        @endforeach
    @endif
</div>
