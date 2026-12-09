@push('head')
    <meta name="robots" content="noindex, nofollow, noarchive">
@endpush

<x-layouts.prospect>
    <x-slot name="title">Public business profile report</x-slot>

    <x-prospects.report-content :report="$report" :token="$token" :pdf-url="$token ? route('prospect-reports.pdf', ['token' => $token]) : null" />
</x-layouts.prospect>
