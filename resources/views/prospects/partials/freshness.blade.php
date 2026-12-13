<h3 @class(['mt-4 text-lg font-semibold text-slate-950' => ! $pdf])>How current this evidence is</h3>
<table @class(['mt-2 min-w-full text-left text-base' => ! $pdf, 'info-table' => $pdf])>
    @foreach ($freshness['rows'] as $row)
        <tr @class(['border-b border-slate-100' => ! $pdf])><td @class(['py-1 pr-4 text-slate-600' => ! $pdf])>{{ $row['label'] }}</td><td @class(['py-1 text-slate-900' => ! $pdf])>{{ $row['value'] }}</td></tr>
    @endforeach
</table>
@if ($freshness['reuse_note'])
    <p @class(['mt-2 text-sm text-slate-600' => ! $pdf, 'muted' => $pdf])>{{ $freshness['reuse_note'] }}</p>
@endif
