<div class="space-y-4">
    <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm">
        <div>
            <h2 class="text-lg font-semibold text-gray-950">{{ __('Start a review request campaign') }}</h2>
            <p class="mt-1 text-sm text-gray-600">{{ __('Create a campaign, add consented leads, then preview and send.') }}</p>

            <div class="mt-4 grid gap-3 md:grid-cols-3">
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <x-filament::icon icon="heroicon-o-map-pin" class="h-5 w-5 text-gray-400" />
                        <span class="text-sm font-medium text-gray-950">{{ __('1. Choose location and channel') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Pick the location, channel, and review link.') }}</p>
                </div>
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <x-filament::icon icon="heroicon-o-user-group" class="h-5 w-5 text-gray-400" />
                        <span class="text-sm font-medium text-gray-950">{{ __('2. Add consented leads') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Import a CSV or add leads manually.') }}</p>
                </div>
                <div class="rounded-md border border-gray-200 p-3">
                    <div class="flex items-center gap-2">
                        <x-filament::icon icon="heroicon-o-paper-airplane" class="h-5 w-5 text-gray-400" />
                        <span class="text-sm font-medium text-gray-950">{{ __('3. Preview and send') }}</span>
                    </div>
                    <p class="mt-1 pl-7 text-sm text-gray-600">{{ __('Check readiness, then send or schedule.') }}</p>
                </div>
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

    <section x-data="{ open: false }" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
        <button type="button" x-on:click="open = !open" class="flex w-full items-center justify-between text-left">
            <span class="text-sm font-medium text-gray-700">{{ __('How Review Requests work') }}</span>
            <x-filament::icon icon="heroicon-o-chevron-down" class="h-5 w-5 text-gray-400 transition" ::class="{ 'rotate-180': open }" />
        </button>
        <div x-show="open" x-collapse class="mt-3 space-y-3 border-t border-gray-100 pt-3 text-sm text-gray-600">
            <div class="flex gap-3">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">1</span>
                <div>
                    <p class="font-medium text-gray-900">{{ __('Configure sender settings') }}</p>
                    <p>{{ __('Add SMTP for email or Twilio for SMS.') }}</p>
                </div>
            </div>
            <div class="flex gap-3">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">2</span>
                <div>
                    <p class="font-medium text-gray-900">{{ __('Download the CSV template') }}</p>
                    <p>{{ __('Prepare consented customers using the required CSV columns.') }}</p>
                </div>
            </div>
            <div class="flex gap-3">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">3</span>
                <div>
                    <p class="font-medium text-gray-900">{{ __('Create a campaign') }}</p>
                    <p>{{ __('Choose the location, channel, review link, and message.') }}</p>
                </div>
            </div>
            <div class="flex gap-3">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">4</span>
                <div>
                    <p class="font-medium text-gray-900">{{ __('Add consented leads') }}</p>
                    <p>{{ __('Import a CSV or add leads manually.') }}</p>
                </div>
            </div>
            <div class="flex gap-3">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-semibold text-gray-600">5</span>
                <div>
                    <p class="font-medium text-gray-900">{{ __('Preview, then send or schedule') }}</p>
                    <p>{{ __('Greplio checks sender setup, review link, consent, and compliance before sending.') }}</p>
                </div>
            </div>
            <div class="rounded-md border border-amber-200 bg-amber-50 p-3">
                <p class="text-xs font-semibold text-amber-900">{{ __('Compliance note') }}</p>
                <p class="mt-1 text-xs text-amber-800">{{ __('Only send to customers who gave permission. Do not offer rewards, filter unhappy customers, or ask only for 5-star reviews.') }}</p>
            </div>
        </div>
    </section>
</div>
