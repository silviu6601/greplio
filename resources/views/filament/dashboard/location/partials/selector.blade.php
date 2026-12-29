@php
    use App\Filament\Dashboard\Pages\Dashboard;
    use App\Filament\Dashboard\Pages\Location\Overview;
    use App\Filament\Dashboard\Pages\Onboarding\AddLocation;

    $context = app(\App\Services\LocationContext::class);
    $tenant = filament()->getTenant();
    $locations = $context->all(auth()->user(), $tenant);
    $current = $context->current(auth()->user(), $tenant);
    $status = fn ($location): string => match ($location->google_connection_status) {
        'connected' => __('Connected to Google'),
        'connecting' => __('Connecting to Google'),
        'error' => __('Connection needs attention'),
        default => __('Not connected to Google'),
    };
    // Switching keeps the reader on the same screen when that screen belongs to a business.
    $here = request()->route('location') !== null ? request()->route()->getName() : null;
    $link = fn ($location): string => $here === null
        ? Overview::getUrl(['location' => $location->id])
        : route($here, ['tenant' => $tenant, 'location' => $location->id]);
    $canAdd = app(\App\Services\LocationAccessService::class)->canCreate(auth()->user(), $tenant);
@endphp

@if ($current || $canAdd)
<div class="relative {{ $class }}" role="region" aria-label="{{ __('Business selector') }}" x-data="{ open: false, term: '' }" x-on:keydown.escape.window="if (open) { open = false; if ($el.contains(document.activeElement)) $refs.trigger.focus() }" x-on:click.outside="open = false" x-on:focusout="if ($event.relatedTarget && ! $el.contains($event.relatedTarget)) open = false">
    @if ($current)
        <button type="button" x-ref="trigger" x-on:click="open = ! open" x-bind:aria-expanded="open" aria-controls="{{ $id }}"
            class="flex min-h-11 w-full items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-1 text-start dark:border-white/10 dark:bg-gray-900">
            <span class="min-w-0 flex-1">
                <span class="sr-only">{{ __('Business') }}:</span>
                <span class="block truncate text-sm font-bold text-gray-950 dark:text-white">{{ $current->name }}</span>
                <span class="block truncate text-xs text-gray-600 dark:text-gray-400">{{ $status($current) }}</span>
            </span>
            <x-filament::icon icon="heroicon-o-chevron-up-down" class="h-5 w-5 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
        </button>

        <div id="{{ $id }}" x-show="open" x-cloak class="absolute end-0 z-30 mt-1 w-full min-w-72 space-y-2 rounded-lg border border-gray-200 bg-white p-2 shadow-lg dark:border-white/10 dark:bg-gray-900">
            @if ($locations->count() > 5)
                <x-filament::input.wrapper>
                    <x-filament::input type="search" x-model="term" :placeholder="__('Search businesses')" :aria-label="__('Search businesses')" />
                </x-filament::input.wrapper>
            @endif
            <ul class="max-h-64 overflow-y-auto">
                @foreach ($locations as $location)
                    <li x-show="@js(mb_strtolower($location->name)).includes(term.toLowerCase())">
                        <a href="{{ $link($location) }}" @if ($location->is($current)) aria-current="true" @endif
                            class="block min-h-11 rounded-md px-2 py-1.5 text-sm hover:bg-gray-50 dark:hover:bg-white/5 {{ $location->is($current) ? 'font-bold' : '' }}">
                            <span class="block break-words text-gray-950 dark:text-white">{{ $location->name }}</span>
                            @if (filled($location->google_location_address))
                                <span class="block break-words text-xs text-gray-600 dark:text-gray-400">{{ $location->formattedGoogleAddress() }}</span>
                            @endif
                            <span class="block text-xs text-gray-600 dark:text-gray-400">{{ $status($location) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
            @if ($canAdd)
                <x-filament::button tag="a" color="gray" :href="AddLocation::getUrl()" icon="heroicon-o-plus" class="min-h-11 w-full">{{ __('Add business') }}</x-filament::button>
            @endif
        </div>
    @else
        <x-filament::button tag="a" color="gray" :href="AddLocation::getUrl()" icon="heroicon-o-plus" class="min-h-11 w-full">{{ __('Add business') }}</x-filament::button>
    @endif
</div>
@endif
