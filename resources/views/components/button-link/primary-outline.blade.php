<x-button-link.default
    {{ $attributes }}
    {{ $attributes->merge(['class' => 'border border-primary-700 text-primary-700 bg-transparent hover:bg-primary-50 hover:text-primary-900 focus:ring-primary-700 dark:border-primary-300 dark:bg-transparent dark:text-primary-300 dark:hover:bg-primary-500/10 dark:hover:text-primary-200 dark:focus:ring-primary-300']) }}
>
    {{ $slot }}
</x-button-link.default>
