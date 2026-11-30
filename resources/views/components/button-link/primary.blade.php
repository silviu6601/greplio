<x-button-link.default
    {{ $attributes }}
    {{ $attributes->merge(['class' => 'text-primary-950 bg-primary-500 hover:bg-primary-400 hover:text-primary-950 focus:ring-primary-700 dark:bg-primary-500 dark:text-primary-950 dark:hover:bg-primary-400 dark:hover:text-primary-950 dark:focus:ring-primary-300']) }}
>
    {{ $slot }}
</x-button-link.default>
