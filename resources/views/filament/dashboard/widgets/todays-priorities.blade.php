<div>
    <h2 class="mb-3 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __("Today's priorities") }}</h2>

    @if($priorities->isEmpty())
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-6 text-center dark:border-gray-700 dark:bg-gray-800">
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No priorities right now. Everything looks good.') }}</p>
        </div>
    @else
        <div class="space-y-2">
            @foreach($priorities as $item)
                <div class="flex items-start gap-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <span class="mt-0.5 shrink-0 rounded-full px-2 py-0.5 text-xs font-medium
                        @if($item['status_color'] === 'danger') bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-400
                        @else bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-400
                        @endif
                    ">{{ $item['status'] }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['location_name'] }} · {{ $item['reason'] }}</p>
                    </div>
                    @if($item['link'])
                        <a href="{{ $item['link'] }}" class="shrink-0 text-xs text-blue-600 hover:underline dark:text-blue-400">{{ __('Open') }}</a>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
