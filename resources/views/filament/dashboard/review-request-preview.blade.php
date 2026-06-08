<div class="space-y-4">
    @forelse ($messages as $message)
        <div class="rounded-lg border border-gray-200 p-4">
            <div class="text-sm font-medium">{{ $message['destination'] }}</div>
            @if ($message['subject'])
                <div class="mt-2 text-sm">{{ $message['subject'] }}</div>
            @endif
            <pre class="mt-2 whitespace-pre-wrap text-sm">{{ $message['body'] }}</pre>
        </div>
    @empty
        <p>{{ __('Add recipients to preview messages.') }}</p>
    @endforelse
</div>
