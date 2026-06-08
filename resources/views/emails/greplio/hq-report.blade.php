<p>{{ __('Your Greplio HQ report is attached as a PDF.') }}</p>

<p>
    {{ __('Period') }}:
    {{ $report->period_start?->toDateString() }}
    -
    {{ $report->period_end?->toDateString() }}
</p>

<p>{{ __('Greplio does not include raw provider payloads, reviewer profile URLs, images, prompts, API keys, or secrets in this email.') }}</p>
