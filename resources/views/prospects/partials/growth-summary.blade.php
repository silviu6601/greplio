@php
    $muted = $pdf ? 'muted' : 'text-sm leading-6 text-slate-600';
    $body = $pdf ? '' : 'text-base leading-7 text-slate-800';
    $sub = $pdf ? '' : 'mt-6 text-lg font-semibold text-slate-950';
@endphp
<h2 id="growth-summary-heading" @class(['text-2xl font-semibold text-slate-950' => ! $pdf])>What matters for your business</h2>
<p @class(['mt-2 text-lg font-medium text-slate-950' => ! $pdf])>{{ $summary['headline'] }}</p>

@foreach ($summary['priorities'] as $priority)
    <div @class(['keep-together' => $pdf, 'mt-4 rounded-xl border border-slate-200 p-4' => ! $pdf]) data-priority="{{ $priority['id'] }}">
        <h3 @class(['text-lg font-semibold text-slate-950' => ! $pdf])>{{ $loop->iteration }}. {{ $priority['title'] }}</h3>
        <p @class([$body, 'mt-1' => ! $pdf])>{{ $priority['fact'] }} {{ $priority['why'] }}</p>
        <p @class([$body, 'mt-2' => ! $pdf])><strong>{{ $priority['owner'] }}:</strong> {{ $priority['action'] }}</p>
        <p @class([$muted, 'mt-1' => ! $pdf])>@if ($priority['needs'])From you: {{ $priority['needs'] }} @endif How we check: {{ $priority['measure'] }} {{ $priority['later'] }}</p>
    </div>
@endforeach

@if ($summary['working'] !== [])
    <h3 @class([$sub])>Already working for you</h3>
    <ul @class(['mt-2 list-disc space-y-1 pl-5 text-base leading-7 text-slate-800' => ! $pdf])>
        @foreach ($summary['working'] as $strength)<li>{{ $strength }}</li>@endforeach
    </ul>
@endif

@if ($summary['prepared'] !== [])
    <h3 @class([$sub])>What I have already prepared (not published)</h3>
    <ul @class(['mt-2 list-disc space-y-1 pl-5 text-base leading-7 text-slate-800' => ! $pdf])>
        @foreach ($summary['prepared'] as $item)<li>{{ $item }}</li>@endforeach
    </ul>
@endif

<h3 @class([$sub])>What happens next</h3>
<p @class([$body, 'mt-2' => ! $pdf])>{{ $summary['next'] }}</p>

@if ($summary['business'] || $summary['journey'] !== [])
    <h3 @class([$sub])>How your customers are likely to choose</h3>
    <p @class([$muted, 'mt-1' => ! $pdf])>This is my reading of your business, not something I measured.</p>
    @if ($summary['business'])
        <p @class([$body, 'mt-2' => ! $pdf])>{{ $summary['business']['kind'] }} {{ $summary['business']['how_customers_choose'] }}</p>
    @endif
    @if ($summary['journey'] !== [])
        <table @class(['mt-2 min-w-full text-left text-base' => ! $pdf])>
            @foreach ($summary['journey'] as $stage)
                <tr @class(['border-b border-slate-100 align-top' => ! $pdf])><td @class(['py-2 pr-4 text-slate-950' => ! $pdf])>{{ $stage['question'] }}</td><td @class(['py-2 text-slate-700' => ! $pdf])>{{ $stage['status'] }}</td></tr>
            @endforeach
        </table>
    @endif
    @if ($summary['business']['unknown'] ?? [])
        <p @class([$muted, 'mt-2' => ! $pdf])>I do not know yet: {{ implode('; ', array_map(fn (string $item): string => rtrim($item, '.'), $summary['business']['unknown'])) }}.</p>
    @endif
@endif

@if ($summary['also'] !== [])
    <p @class([$muted, 'mt-4' => ! $pdf])><strong>Can wait:</strong> {{ implode(' · ', $summary['also']) }}</p>
@endif
@foreach ($summary['history'] as $line)
    <p @class([$muted, 'mt-2' => ! $pdf])>{{ $line }}</p>
@endforeach
<p @class([$muted, 'mt-3' => ! $pdf])>Nothing is published without your approval, and no ranking or revenue result is promised.</p>
