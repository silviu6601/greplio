@php
    $muted = $pdf ? 'muted' : 'text-sm leading-6 text-slate-600';
    $body = $pdf ? '' : 'text-base leading-7 text-slate-800';
    $sub = $pdf ? '' : 'mt-6 text-lg font-semibold text-slate-950';
@endphp
<h2 id="measurement-heading" @class(['text-2xl font-semibold text-slate-950' => ! $pdf])>How we'll measure progress</h2>
<p @class(['mt-3 text-base leading-7 text-slate-800' => ! $pdf])>{{ $measurement['intro'] }}</p>

@foreach ($measurement['groups'] as $group)
    <h3 @class([$sub])>{{ $group['title'] }}</h3>
    <ul @class(['mt-2 list-disc space-y-2 pl-5 text-base leading-7 text-slate-800' => ! $pdf])>
        @foreach ($group['measures'] as $measure)
            <li>{{ $measure['text'] }} <span @class([$muted])>{{ $measure['status'] }}</span></li>
        @endforeach
    </ul>
@endforeach

<p @class([$muted, 'mt-4' => ! $pdf])>{{ $measurement['note'] }}</p>
