<div class="space-y-4 text-sm">
    @if ($item->summary)<p class="text-gray-600 dark:text-gray-400">{{ $item->summary }}</p>@endif
    <p class="whitespace-pre-line break-words rounded-lg bg-gray-50 p-3 text-gray-800 dark:bg-white/5 dark:text-gray-200">{{ $item->body ?: __('No text yet.') }}</p>
    @if ($item->call_to_action)<p class="font-medium text-primary-700 dark:text-primary-300">{{ $item->call_to_action }}</p>@endif
    @if ($item->media_request)
        <p class="text-warning-700 dark:text-warning-300">{{ __('Photo needed') }}: {{ data_get($item->media_request, 'request') }}</p>
        @if (data_get($item->media_request, 'upload_url'))
            <p class="break-all text-gray-500 dark:text-gray-400">{{ __('Upload link') }}: {{ data_get($item->media_request, 'upload_url') }}</p>
        @endif
    @endif
</div>
