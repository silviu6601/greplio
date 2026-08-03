<div x-data="{ open: false }" class="mt-4 rounded-xl border border-gray-200 bg-gray-50/50 transition hover:bg-gray-50">
    <button
        x-on:click="open = !open"
        class="flex w-full items-center gap-3 p-4 text-left"
    >
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-100 text-blue-600">
            <x-filament::icon icon="heroicon-o-information-circle" class="h-4 w-4" />
        </span>
        <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-gray-950">{{ __('Setup, consent, and compliance guide') }}</p>
            <p class="text-xs text-gray-500">{{ __('What to check before sending review requests') }}</p>
        </div>
        <x-filament::icon
            icon="heroicon-o-chevron-down"
            x-bind:class="open ? 'rotate-180' : ''"
            class="h-4 w-4 shrink-0 text-gray-400 transition-transform"
        />
    </button>

    <div x-show="open" x-collapse>
        <div class="grid gap-4 border-t border-gray-200 p-4 md:grid-cols-2">
            {{-- Before sending --}}
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wide text-emerald-700">{{ __('Before sending') }}</h3>
                <ul class="mt-2.5 space-y-2">
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-500" />
                        <span class="text-sm text-gray-700">{{ __('Connect email or SMS sender.') }}</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-500" />
                        <span class="text-sm text-gray-700">{{ __('Choose the correct location and review link.') }}</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-500" />
                        <span class="text-sm text-gray-700">{{ __('Add only customers who gave permission.') }}</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-500" />
                        <span class="text-sm text-gray-700">{{ __('Preview the campaign before sending.') }}</span>
                    </li>
                </ul>
            </div>

            {{-- Avoid --}}
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wide text-amber-700">{{ __('Avoid') }}</h3>
                <ul class="mt-2.5 space-y-2">
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-x-circle" class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
                        <span class="text-sm text-gray-700">{{ __('Do not offer rewards for reviews.') }}</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-x-circle" class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
                        <span class="text-sm text-gray-700">{{ __('Do not filter unhappy customers.') }}</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-x-circle" class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
                        <span class="text-sm text-gray-700">{{ __('Do not ask only for 5-star reviews.') }}</span>
                    </li>
                    <li class="flex items-start gap-2">
                        <x-filament::icon icon="heroicon-o-x-circle" class="mt-0.5 h-4 w-4 shrink-0 text-amber-500" />
                        <span class="text-sm text-gray-700">{{ __('Do not send without consent.') }}</span>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</div>
