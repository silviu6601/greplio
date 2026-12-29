<div class="space-y-4 text-sm">
    <ul class="list-disc space-y-1 pl-5 text-gray-700 dark:text-gray-300">
        @forelse ((array) ($finding['evidence'] ?? []) as $evidence)
            <li class="break-words">{{ $evidence }}</li>
        @empty
            <li>{{ __('No further detail was recorded.') }}</li>
        @endforelse
    </ul>
    @if ($finding['recommended_action'])
        <p class="font-medium text-gray-950 dark:text-white">{{ __('Next review step') }}: {{ $finding['recommended_action'] }}</p>
    @endif
    @if ($finding['requires_customer_input'] ?? false)
        <p class="font-semibold text-warning-700 dark:text-warning-300">{{ __('This may need your confirmation.') }}</p>
    @endif
</div>
