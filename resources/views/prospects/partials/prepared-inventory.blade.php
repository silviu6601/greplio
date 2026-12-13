<h2 id="inventory-heading" @class(['text-2xl font-semibold text-slate-950' => ! $pdf])>Everything I have prepared so far</h2>
@if ($inventory['ready'] === [])
    <p @class(['mt-2 text-base text-slate-700' => ! $pdf])>Nothing is ready yet: I need facts from you first.</p>
@else
    <table @class(['mt-3 min-w-full text-left text-base' => ! $pdf])>
        @foreach ($inventory['ready'] as $row)
            <tr @class(['border-b border-slate-100 align-top' => ! $pdf])><td @class(['py-2 pr-4 font-medium text-slate-950' => ! $pdf])>{{ $row['item'] }}</td><td @class(['py-2 text-slate-700' => ! $pdf])>{{ $row['state'] }}</td></tr>
        @endforeach
    </table>
@endif
@if ($inventory['waiting'] !== [])
    <h3 @class(['mt-4 text-lg font-semibold text-slate-950' => ! $pdf])>Not prepared yet</h3>
    <table @class(['mt-2 min-w-full text-left text-base' => ! $pdf])>
        @foreach ($inventory['waiting'] as $row)
            <tr @class(['border-b border-slate-100 align-top' => ! $pdf])><td @class(['py-2 pr-4 font-medium text-slate-950' => ! $pdf])>{{ $row['item'] }}</td><td @class(['py-2 text-slate-700' => ! $pdf])>{{ $row['state'] }}</td></tr>
        @endforeach
    </table>
@endif
<p @class(['mt-3 text-sm text-slate-600' => ! $pdf, 'muted' => $pdf])>Nothing has been published.</p>
