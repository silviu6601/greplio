<x-button-link.default
    {{ $attributes }}
    {{ $attributes->merge(['class' => 'relative text-primary-950 after:bg-primary-500 hover:bg-primary-400 hover:text-primary-950 before:rounded-full after:rounded-full overflow-hidden inline-flex p-[2px]!']) }}
>
    <span class="absolute inset-[-1000%] animate-[spin_2s_linear_infinite] bg-[conic-gradient(from_90deg_at_50%_50%,var(--color-primary-300)_0%,var(--color-primary-500)_50%,var(--color-primary-700)_100%)]"></span><span class="inline-flex items-center justify-center w-full h-full px-5 py-2 text-sm text-primary-700 rounded-full cursor-pointer bg-white backdrop-blur-3xl dark:bg-gray-900 dark:text-primary-300">
        {{ $slot }}
    </span>
</x-button-link.default>
