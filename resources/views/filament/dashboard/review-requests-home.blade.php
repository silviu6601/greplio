<div class="space-y-4">
    <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm">
        <div>
            <h2 class="text-lg font-semibold text-gray-950">{{ __('Review request flow') }}</h2>
            <p class="mt-1 text-sm text-gray-600">{{ __('Set up sending, create a campaign, add consented leads, then preview and send.') }}</p>

            <div class="mt-4 grid gap-3 md:grid-cols-4">
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">1</span>
                        <span class="text-sm font-medium text-gray-950">{{ __('Set up sending') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Connect email or SMS before sending campaigns.') }}</p>
                </div>
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">2</span>
                        <span class="text-sm font-medium text-gray-950">{{ __('Create a campaign') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Choose the location, channel, review link, and message.') }}</p>
                </div>
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">3</span>
                        <span class="text-sm font-medium text-gray-950">{{ __('Add consented leads') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Import a CSV or add leads manually.') }}</p>
                </div>
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">4</span>
                        <span class="text-sm font-medium text-gray-950">{{ __('Preview and send') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Check sender, review link, consent, and compliance before sending.') }}</p>
                </div>
            </div>

            <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3 dark:border-amber-500/20 dark:bg-amber-500/10">
                <p class="text-xs text-amber-800 dark:text-amber-200">{{ __('Only send to customers who gave permission. Do not offer rewards, filter unhappy customers, or ask only for 5-star reviews.') }}</p>
            </div>
        </div>
    </section>

    <section class="grid gap-3 md:grid-cols-4">
        @foreach ($statusCards as $card)
            <a href="{{ $settingsUrl }}" @class([
                'rounded-lg border bg-white p-4 shadow-sm transition hover:bg-gray-50',
                'border-emerald-200' => $card['tone'] === 'ready',
                'border-amber-200' => $card['tone'] === 'warning',
                'border-gray-200' => $card['tone'] === 'neutral',
            ])>
                <div class="flex items-center gap-2">
                    @if ($card['tone'] === 'ready')
                        <x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 text-emerald-600" />
                    @elseif ($card['tone'] === 'warning')
                        <x-filament::icon icon="heroicon-o-exclamation-circle" class="h-5 w-5 text-amber-600" />
                    @else
                        <x-filament::icon icon="heroicon-o-clock" class="h-5 w-5 text-gray-400" />
                    @endif
                    <span class="text-sm font-medium text-gray-600">{{ $card['label'] }}</span>
                </div>
                <div @class([
                    'mt-2 text-sm font-semibold',
                    'text-emerald-700' => $card['tone'] === 'ready',
                    'text-amber-700' => $card['tone'] === 'warning',
                    'text-gray-950' => $card['tone'] === 'neutral',
                ])>{{ $card['status'] }}</div>
                @if ($card['tone'] === 'warning')
                    <div class="mt-1 text-xs font-medium text-primary-600">{{ __('Configure') }}</div>
                @endif
            </a>
        @endforeach
    </section>
</div>
