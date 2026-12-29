@props(['title', 'note' => null])
@php($id = 'section-'.\Illuminate\Support\Str::slug($title))
<section {{ $attributes->class(['greplio-card space-y-3']) }} aria-labelledby="{{ $id }}">
    <h2 id="{{ $id }}" class="greplio-section-title">{{ $title }}</h2>
    @if ($note)<p class="greplio-supporting">{{ $note }}</p>@endif
    {{ $slot }}
</section>
