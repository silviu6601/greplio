<x-button-link.default
    {{ $attributes }}
    {{ $attributes->merge(['class' => '
relative z-0 text-primary-950 after:bg-primary-500 hover:bg-primary-400 hover:text-primary-950 before:rounded-full glowing-button after:rounded-full

']) }}
>
    {{ $slot }}
</x-button-link.default>

