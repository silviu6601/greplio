@php($connectionSuccess = session('location_connection_success'))
@if (is_array($connectionSuccess))
        <div
            x-data="{ visible: true }"
            x-show="visible"
            role="status"
            class="mb-3 flex items-start justify-between gap-2 rounded-lg bg-success-50 px-3 py-1.5 text-success-800 dark:bg-success-500/10 dark:text-success-200"
        >
            <div>
                <p class="font-semibold">{{ __("I've connected your business!") }}</p>
                @if (filled($connectionSuccess['name'] ?? null))
                    <p class="mt-0.5 text-sm font-medium">{{ $connectionSuccess['name'] }}</p>
                @endif
            </div>
            <x-filament::icon-button
                color="gray"
                icon="heroicon-o-x-mark"
                :label="__('Dismiss connection confirmation')"
                x-on:click="visible = false"
            />
        </div>
@endif
