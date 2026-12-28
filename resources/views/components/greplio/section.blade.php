@props(['title', 'note' => null])
@php($id = 'section-'.\Illuminate\Support\Str::slug($title))
<section {{ $attributes->class(['space-y-3 rounded-lg border border-gray-200 p-4 dark:border-white/10']) }} aria-labelledby="{{ $id }}">
    <h2 id="{{ $id }}" class="greplio-section-title">{{ $title }}</h2>
    @if ($note)<p class="greplio-supporting">{{ $note }}</p>@endif
    {{ $slot }}
</section>
