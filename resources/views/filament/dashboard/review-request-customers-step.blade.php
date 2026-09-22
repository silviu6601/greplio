{{--
    Step 32B — the Customers step of the campaign builder. Customers are added
    right after the campaign is created, so the create page only states the
    next step. Consent and eligibility stay enforced by the relation manager.
--}}
@php
    $record ??= null;
    $selectedCount = (int) ($selectedCount ?? 0);
    $importUrl ??= null;
@endphp

@if ($record === null)
    <p class="text-sm text-gray-600 dark:text-gray-300">
        {{ __('Greplio creates the campaign first — then you add the customers who gave permission.') }}
    </p>
@else
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm font-medium text-gray-950 dark:text-white">
            {{ $selectedCount > 0
                ? trans_choice('{1} :count customer selected|[_2,*] :count customers selected', $selectedCount, ['count' => $selectedCount])
                : __('0 customers selected') }}
        </p>

        <div class="flex flex-wrap items-center gap-2">
            <x-filament::button
                type="button"
                size="sm"
                color="gray"
                x-on:click="$dispatch('review-request-add-customer')"
            >
                {{ __('Add customers') }}
            </x-filament::button>

            @if ($importUrl !== null)
                <x-filament::button tag="a" href="{{ $importUrl }}" size="sm" color="gray">
                    {{ __('Import CSV') }}
                </x-filament::button>
            @endif
        </div>
    </div>

    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
        {{ __('Only customers with recorded permission are eligible. Manage the list in the Customers table below.') }}
    </p>
@endif
