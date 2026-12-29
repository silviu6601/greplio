<div class="space-y-4 text-sm text-gray-700 dark:text-gray-300">
    <p>{{ __('Reviews') }}: {{ $week['unanswered'] ?? __('not read') }} {{ __('unanswered') }} / {{ $week['total'] }}</p>
    <p>{{ __('Completed actions') }}: {{ $week['completed'] }}</p>
    @if ($week['attention'])
        <ul class="list-inside list-disc space-y-1">
            @foreach ($week['attention'] as $item)<li>{{ $item }}</li>@endforeach
        </ul>
    @elseif ($week['result'] === 'clear')
        <p>{{ __('Nothing needs your decision right now.') }}</p>
    @else
        <p>{{ __('Not enough current data to confirm the profile is healthy.') }}</p>
    @endif
</div>
