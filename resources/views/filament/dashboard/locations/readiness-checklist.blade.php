<div class="space-y-4">
    <div class="flex items-center gap-2">
        @if($result['overall'] === 'ready')
            <span class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-700 dark:bg-green-500/20 dark:text-green-400">{{ __('Ready') }}</span>
        @elseif($result['overall'] === 'warning')
            <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-700 dark:bg-amber-500/20 dark:text-amber-400">{{ __('Warnings') }}</span>
        @else
            <span class="rounded-full bg-red-100 px-2.5 py-0.5 text-xs font-semibold text-red-700 dark:bg-red-500/20 dark:text-red-400">{{ __('Needs setup') }}</span>
        @endif
        <span class="text-sm text-gray-500 dark:text-gray-400">
            {{ __(':ready ready, :needs need setup', ['ready' => $result['ready_count'], 'needs' => $result['needs_setup_count']]) }}
        </span>
    </div>

    <div class="divide-y divide-gray-100 dark:divide-gray-700">
        @foreach($result['checks'] as $check)
            <div class="flex items-start gap-3 py-2.5">
                <span class="mt-0.5 shrink-0">
                    @if($check['status'] === 'ready')
                        <x-heroicon-o-check-circle class="h-5 w-5 text-green-500" />
                    @elseif($check['status'] === 'warning')
                        <x-heroicon-o-exclamation-triangle class="h-5 w-5 text-amber-500" />
                    @else
                        <x-heroicon-o-x-circle class="h-5 w-5 text-red-400" />
                    @endif
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ $check['label'] }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $check['explanation'] }}</p>
                    @if($check['next_step'])
                        <p class="mt-0.5 text-xs text-blue-600 dark:text-blue-400">{{ $check['next_step'] }}</p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
