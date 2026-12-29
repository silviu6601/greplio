@php
    [$heading, $note] = match ($progress['state']) {
        'importing' => [__('Your business is connected!'), __('Greplio is getting to know your business. Your dashboard is available while this happens.')],
        'ready' => [__('Your business information is ready'), null],
        'paused' => [__('Your business is connected'), __('Business information collection is temporarily unavailable.')],
        'failed' => [__('Your business is connected'), __("We couldn't retrieve some information.")],
        default => [__('Your business is connected'), __('Some business information is still unavailable.')],
    };
    $states = [
        'waiting' => [__('Waiting to start'), 'gray'], 'importing' => [__('Importing'), 'info'], 'completed' => [__('Done'), 'success'],
        'partial' => [__('Partly available'), 'warning'], 'paused' => [__('Paused'), 'warning'], 'failed' => [__('Not available'), 'danger'],
    ];
    $rows = array_merge([['label' => 'Google Business Profile connected', 'state' => 'completed', 'count' => null]], $progress['rows']);
@endphp

<section class="greplio-card space-y-2" aria-labelledby="progress-heading" role="status" @if ($progress['state'] === 'importing') wire:poll.10s @endif>
    <h2 id="progress-heading" class="greplio-section-title">{{ $heading }}</h2>
    @if ($note)
        <p class="greplio-supporting">{{ $note }}</p>
    @endif
    <ul class="divide-y divide-gray-200 dark:divide-white/10">
        @foreach ($rows as $row)
            <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                <span class="greplio-body">{{ __($row['label']) }}@if ($row['count'] !== null && in_array($row['state'], ['completed', 'partial'], true)) ({{ trans_choice(':count review|:count reviews', $row['count']) }})@endif</span>
                <x-filament::badge :color="$states[$row['state']][1]">{{ $states[$row['state']][0] }}</x-filament::badge>
            </li>
        @endforeach
    </ul>
</section>
