<div class="space-y-4">
    {{-- How it works — polished step overview --}}
    <section class="rounded-xl border border-gray-200 bg-white p-4">
        <h2 class="text-sm font-semibold text-gray-950">{{ __('How it works') }}</h2>
        <p class="mt-0.5 text-sm text-gray-500">{{ __('Set up sending, add consented leads, then preview before sending.') }}</p>

        <div class="mt-4 grid gap-2.5 md:grid-cols-4">
            <div class="rounded-lg border border-gray-200 p-3 transition hover:border-gray-300">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">1</span>
                <p class="mt-2 text-sm font-semibold text-gray-950">{{ __('Set up sending') }}</p>
                <p class="mt-1 text-xs text-gray-600">{{ __('Connect email or SMS before sending campaigns.') }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 transition hover:border-gray-300">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">2</span>
                <p class="mt-2 text-sm font-semibold text-gray-950">{{ __('Create a campaign') }}</p>
                <p class="mt-1 text-xs text-gray-600">{{ __('Choose the location, channel, review link, and message.') }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 transition hover:border-gray-300">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">3</span>
                <p class="mt-2 text-sm font-semibold text-gray-950">{{ __('Add consented leads') }}</p>
                <p class="mt-1 text-xs text-gray-600">{{ __('Import a CSV or add leads manually.') }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 transition hover:border-gray-300">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">4</span>
                <p class="mt-2 text-sm font-semibold text-gray-950">{{ __('Preview and send') }}</p>
                <p class="mt-1 text-xs text-gray-600">{{ __('Check sender, review link, consent, and compliance before sending.') }}</p>
            </div>
        </div>

        {{-- Read more — expandable help card inside How it works --}}
        @include('filament.dashboard.review-requests-read-more')
    </section>

    {{-- Status cards — icons, tinted backgrounds, Configure button --}}
    <section class="grid gap-3 md:grid-cols-4">
        @foreach ($statusCards as $card)
            @php
                $isReady = $card['tone'] === 'ready';
                $isWarning = $card['tone'] === 'warning';
                $cardClasses = \Illuminate\Support\Arr::toCssClasses([
                    'rounded-xl border bg-white p-4 transition hover:shadow-sm',
                    'border-emerald-200 bg-emerald-50/40' => $isReady,
                    'border-amber-200 bg-amber-50/50' => $isWarning,
                    'border-gray-200' => !$isReady && !$isWarning,
                ]);
                $iconClasses = 'h-8 w-8 rounded-full flex items-center justify-center shrink-0';
            @endphp

            <a href="{{ $settingsUrl }}" class="{{ $cardClasses }}">
                <div class="flex items-start gap-3">
                    @if ($isReady)
                        <span class="{{ $iconClasses }} bg-emerald-100 text-emerald-600">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-4 w-4" />
                        </span>
                    @elseif ($isWarning)
                        <span class="{{ $iconClasses }} bg-amber-100 text-amber-600">
                            <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-4 w-4" />
                        </span>
                    @else
                        <span class="{{ $iconClasses }} bg-gray-100 text-gray-400">
                            <x-filament::icon icon="heroicon-o-clock" class="h-4 w-4" />
                        </span>
                    @endif

                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">{{ $card['label'] }}</p>
                        <p @class([
                            'mt-0.5 text-sm font-medium',
                            'text-emerald-700' => $isReady,
                            'text-amber-700' => $isWarning,
                            'text-gray-950' => !$isReady && !$isWarning,
                        ])>{{ $card['status'] }}</p>
                        @if ($isWarning)
                            <span class="mt-1.5 inline-flex items-center rounded-md border border-amber-300 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700 transition hover:bg-amber-100">
                                {{ __('Configure') }}
                            </span>
                        @endif
                    </div>
                </div>
            </a>
        @endforeach
    </section>
</div>
