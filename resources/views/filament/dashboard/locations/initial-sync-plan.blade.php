<div class="space-y-4">
    @if(!$plan['can_start'])
        <div class="rounded-lg border border-red-200 bg-red-50 p-3 dark:border-red-500/20 dark:bg-red-500/10">
            <p class="text-sm font-medium text-red-700 dark:text-red-400">{{ __('Cannot start — readiness issues found.') }}</p>
            @foreach($plan['blocking_issues'] as $issue)
                <p class="mt-1 text-xs text-red-600 dark:text-red-500">{{ $issue['label'] }}: {{ $issue['explanation'] }}</p>
            @endforeach
        </div>
    @else
        <div class="rounded-lg border border-green-200 bg-green-50 p-3 dark:border-green-500/20 dark:bg-green-500/10">
            <p class="text-sm font-medium text-green-700 dark:text-green-400">
                {{ __(':queued steps can start, :after after sync, :skipped skipped', [
                    'queued' => $plan['summary']['ready_to_queue'],
                    'after' => $plan['summary']['ready_after_sync'],
                    'skipped' => $plan['summary']['skipped'],
                ]) }}
            </p>
        </div>

        <div class="divide-y divide-gray-100 dark:divide-gray-700">
            @foreach($plan['steps'] as $step)
                <div class="flex items-start gap-3 py-2.5">
                    <span class="mt-0.5 shrink-0">
                        @if($step['status'] === 'ready_to_queue')
                            <x-heroicon-o-play-circle class="h-5 w-5 text-green-500" />
                        @elseif($step['status'] === 'ready_after_sync')
                            <x-heroicon-o-clock class="h-5 w-5 text-amber-500" />
                        @else
                            <x-heroicon-o-x-circle class="h-5 w-5 text-gray-300 dark:text-gray-600" />
                        @endif
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ $step['label'] }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $step['reason'] }}</p>
                    </div>
                </div>
            @endforeach
        </div>

        <p class="text-xs text-gray-400 dark:text-gray-500">{{ __('No data is published to Google. This is a read-only preview of available setup steps.') }}</p>
    @endif
</div>
