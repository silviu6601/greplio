<div class="space-y-4">
    <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div>
                <h2 class="text-lg font-semibold text-gray-950">{{ __('Send review requests') }}</h2>
                <p class="mt-1 text-sm text-gray-600">{{ __('Ask real customers for honest feedback by email or SMS.') }}</p>
                <div class="mt-4 grid gap-3 md:grid-cols-3">
                    <div class="rounded-md border border-gray-200 p-3">
                        <div class="text-sm font-medium text-gray-950">{{ __('1. Choose a location') }}</div>
                        <p class="mt-1 text-sm text-gray-600">{{ __('Greplio uses that location’s review link.') }}</p>
                    </div>
                    <div class="rounded-md border border-gray-200 p-3">
                        <div class="text-sm font-medium text-gray-950">{{ __('2. Add contacts') }}</div>
                        <p class="mt-1 text-sm text-gray-600">{{ __('Upload a CSV or add one contact manually.') }}</p>
                    </div>
                    <div class="rounded-md border border-gray-200 p-3">
                        <div class="text-sm font-medium text-gray-950">{{ __('3. Preview and send') }}</div>
                        <p class="mt-1 text-sm text-gray-600">{{ __('Check consent, compliance, and readiness first.') }}</p>
                    </div>
                </div>
            </div>
            <a href="{{ $settingsUrl }}" class="inline-flex items-center justify-center rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                {{ __('Open Settings') }}
            </a>
        </div>
    </section>

    @if (count($warningCards) > 0)
        <section class="grid gap-3 md:grid-cols-3">
            @foreach ($warningCards as $warning)
                <a href="{{ $settingsUrl }}" class="rounded-lg border border-amber-200 bg-amber-50 p-4 hover:bg-amber-100">
                    <div class="text-sm font-semibold text-amber-900">{{ $warning['title'] }}</div>
                    <p class="mt-1 text-sm text-amber-800">{{ $warning['description'] }}</p>
                    <div class="mt-3 text-sm font-medium text-amber-950">{{ $warning['action'] }}</div>
                </a>
            @endforeach
        </section>
    @endif
</div>
