@props(['route' => '#'])

@php($selected = request()->routeIs($route))
@php($selectedClass = $selected ? 'text-primary-950 font-semibold' : 'text-primary-900')

<li {{ $attributes }}>
    <a href="{{ str_starts_with($route, '#') ? (route('home') . $route) : route($route) }}" class="text-sm block py-2 px-3 md:p-0 rounded hover:bg-primary-400 hover:text-primary-950 md:hover:bg-transparent md:hover:text-primary-950 dark:text-primary-900 {{ $selectedClass }}">
        {{ $slot }}
    </a>
</li>
