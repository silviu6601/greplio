@props(['elementType' => 'a', 'isDisabled' => false])

@php
    $class = 'inline-block drop-shadow-xl cursor-pointer leading-6 focus-visible:outline-2 focus-visible:outline-solid focus-visible:outline-offset-2 focus-visible:outline-primary-700 dark:focus-visible:outline-primary-300 rounded-full text-sm font-medium px-4 py-2 text-center transition hover:scale-103 ';
@endphp

@if($elementType === 'a')
<a
    {{ $attributes->merge(['class' => $class]) }}
    {{ $attributes }}
    {{ $isDisabled ? 'disabled' : '' }}
>
    {{ $slot }}
</a>
@else
<button
    {{ $attributes->merge(['class' => $class]) }}
    {{ $attributes }}
    {{ $isDisabled ? 'disabled' : '' }}
>
    {{ $slot }}
</button>
@endif
