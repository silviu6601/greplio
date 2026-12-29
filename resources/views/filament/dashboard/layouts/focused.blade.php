<x-filament-panels::layout.simple :max-content-width="\Filament\Support\Enums\Width::ThreeExtraLarge">
    <a href="{{ url('/dashboard') }}" class="fixed start-4 top-4 z-30" aria-label="{{ __('Greplio dashboard') }}">
        <x-filament-panels::logo />
    </a>

    {{ $slot }}
</x-filament-panels::layout.simple>
