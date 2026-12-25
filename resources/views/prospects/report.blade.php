@push('head')
    <meta name="robots" content="noindex, nofollow, noarchive">
@endpush

<x-layouts.prospect>
    <x-slot name="title">Public business profile report</x-slot>

    @if (($growthState ?? null) !== null)
        <div role="status" class="mx-auto my-4 max-w-3xl rounded-xl border border-violet-200 bg-violet-50 px-4 py-3 text-base text-gray-900">
            {{ $growthState === 'failed'
                ? __('I could not finish your Business Growth Report. The findings below are still available.')
                : __('I am preparing your Business Growth Report. Reload this page in a few minutes. The findings below are already available.') }}
        </div>
    @endif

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
