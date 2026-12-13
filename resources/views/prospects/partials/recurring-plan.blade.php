@php
    $muted = $pdf ? 'muted' : 'text-sm leading-6 text-slate-600';
    $body = $pdf ? '' : 'text-base leading-7 text-slate-800';
    $sub = $pdf ? '' : 'mt-6 text-lg font-semibold text-slate-950';
@endphp
<h2 id="recurring-heading" @class(['text-2xl font-semibold text-slate-950' => ! $pdf])>What I'll manage for you every month</h2>
<p @class(['mt-3 text-base leading-7 text-slate-800' => ! $pdf])>{{ $plan['why'] }}</p>

@foreach ($plan['groups'] as $group)
    <h3 @class([$sub])>{{ $group['title'] }}</h3>
    <p @class([$body, 'mt-2' => ! $pdf])>{{ $group['outcome'] }}</p>
    <ul @class(['mt-2 list-disc space-y-2 pl-5 text-base leading-7 text-slate-800' => ! $pdf])>
        @foreach ($group['items'] as $item)
            <li>{{ $item['text'] }} <span @class([$muted])>{{ $item['available'] }}.</span> {{ $item['measure'] }}</li>
        @endforeach
    </ul>
@endforeach

<h3 @class([$sub])>Who does what</h3>
<p @class([$body, 'mt-2' => ! $pdf])><strong>I handle:</strong> {{ implode(' ', $plan['greplio_does']) }}</p>
<p @class([$body, 'mt-2' => ! $pdf])><strong>You only need to:</strong> {{ implode(' ', $plan['owner_does']) }}</p>
<p @class([$muted, 'mt-3' => ! $pdf])>{{ $plan['availability'] }}</p>
