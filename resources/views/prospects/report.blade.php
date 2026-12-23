@push('head')
    <meta name="robots" content="noindex, nofollow, noarchive">
@endpush

<x-layouts.prospect>
    <x-slot name="title">Public business profile report</x-slot>

    @if ($detailed ?? false)
        <x-prospects.report-content :report="$report" :token="$token" :pdf-url="$token ? route('prospect-reports.pdf', ['token' => $token]) : null" />
    @else
        <x-prospects.report-content-v3
            :report="$report"
            :token="$token"
            :pdf-url="$token ? route('prospect-reports.pdf', ['token' => $token]) : null"
            :detailed-url="$token ? route('prospect-reports.show', ['token' => $token, 'detailed' => 1]) : null"
        />
    @endif
</x-layouts.prospect>
