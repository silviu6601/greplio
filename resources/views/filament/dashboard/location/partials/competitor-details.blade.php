@php
    $from = fn (string $field): string => ($competitor['sources'][$field]['source'] ?? null) === 'simulated' ? ' ('.__('simulated').')' : '';
    $date = fn (?string $at): string => $at ? \Illuminate\Support\Carbon::parse($at)->isoFormat('LL') : __('never');
    $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    $rows = [
        __('Reviews') => $competitor['reviews'] === null ? null : __(':reviews reviews, rating :rating', ['reviews' => $competitor['reviews'], 'rating' => $competitor['rating'] ?? __('unknown')]),
        __('Map visibility') => collect($competitor['visibility'] ?? [])->map(fn ($top, $keyword) => __('“:keyword” top three at :count points', ['keyword' => $keyword, 'count' => $top]))->implode('; ') ?: null,
        __('Categories') => ($competitor['categories'] ?? null) ? implode(', ', $competitor['categories']).$from('categories') : null,
        __('Services') => ($competitor['services'] ?? null) ? implode(', ', $competitor['services']).$from('services') : null,
        __('Products') => ($competitor['products'] ?? null) ? implode(', ', $competitor['products']).$from('products') : null,
        __('Opening hours') => ($competitor['hours'] ?? null) ? collect($days)->map(fn ($day) => ucfirst(substr($day, 0, 3)).' '.($competitor['hours'][$day] ?? __('unknown')))->implode('; ').$from('hours') : null,
        __('Posts') => ($competitor['posts'] ?? null) ? __(':count found, latest :date', ['count' => $competitor['posts']['count'], 'date' => $date($competitor['posts']['latest_at'])]).$from('posts') : null,
        __('Website') => ($competitor['website_info'] ?? null) ? __(':count pages read', ['count' => $competitor['website_info']['pages']]).': '.implode('; ', array_slice($competitor['website_info']['titles'], 0, 3)) : null,
    ];
@endphp
<dl class="space-y-3 text-sm">
    @foreach ($rows as $label => $value)
        <div>
            <dt class="font-semibold text-gray-500 dark:text-gray-400">{{ $label }}</dt>
            <dd class="mt-1 break-words text-gray-950 dark:text-white">{{ $value ?? __('not observed') }}</dd>
        </div>
    @endforeach
</dl>
