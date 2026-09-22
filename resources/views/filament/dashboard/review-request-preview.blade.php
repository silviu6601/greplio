{{--
    Step 32B — the single Preview surface of the campaign builder.

    It shows approximately what a customer will receive (no raw review URL, no
    merge tags), and — when customers already exist — the first few personalised
    messages exactly as Greplio will send them.
--}}
@php
    $preview ??= null;
    $messages ??= [];
    $record ??= null;
@endphp

<div class="space-y-4">
    @if ($preview !== null)
        @include('filament.dashboard.review-request-message-preview', $preview)
    @endif

    @if (count($messages) > 0)
        <div class="space-y-3">
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                {{ __('First customers') }}
            </p>

            @foreach ($messages as $message)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $message['destination'] }}</div>
                    @if (filled($message['subject']))
                        <div class="mt-2 text-sm font-medium text-gray-800 dark:text-gray-200">{{ $message['subject'] }}</div>
                    @endif
                    <pre class="mt-2 whitespace-pre-wrap font-sans text-sm text-gray-700 dark:text-gray-300">{{ $message['body'] }}</pre>
                </div>
            @endforeach
        </div>
    @elseif ($preview === null)
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Add customers to preview this message.') }}</p>
    @endif
</div>
