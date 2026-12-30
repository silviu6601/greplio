<ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
    @forelse ($executions as $execution)
        <li class="py-3">
            <p class="break-words">{{ $execution->created_at }} · {{ $execution->operation }} · {{ $execution->provider }} / {{ $execution->model }} · {{ $execution->status }}</p>
            @if ($execution->status === 'blocked')
                <p class="greplio-supporting">{{ __('Blocked before sending: private data may not go to this processor. Nothing was sent and nothing was charged.') }}</p>
            @else
                <p class="greplio-supporting">
                    {{ __('Prompt') }} {{ $execution->prompt ? 'v'.$execution->prompt->version : '—' }} · {{ $execution->duration_ms }} ms · {{ $execution->input_tokens }}/{{ $execution->output_tokens }} {{ __('tokens') }} · ${{ number_format((float) $execution->estimated_cost, 5) }}
                    @if ($execution->error_category) · {{ $execution->error_category }} @endif
                </p>
            @endif
            @if ($snapshot = data_get($execution->input_summary, 'configuration'))
                <details><summary class="cursor-pointer">{{ __('Configuration used') }}</summary><pre class="whitespace-pre-wrap break-words text-xs">{{ json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></details>
            @endif
            @if (! isset($snapshot['attempt_id']) && $execution->provider !== 'deterministic' && $execution->status !== 'blocked')
                <p class="greplio-supporting">{{ __('Older record: the exact request configuration is incomplete.') }}</p>
            @endif
        </li>
    @empty
        <li class="greplio-supporting">{{ __('Nothing has run.') }}</li>
    @endforelse
</ul>
