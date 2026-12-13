<h2 id="methodology-heading" @class(['text-2xl font-semibold text-slate-950' => ! $pdf])>Audit methodology</h2>
<ul @class(['mt-3 list-disc space-y-1 pl-5 text-base leading-6 text-slate-800' => ! $pdf])>
    @foreach ($presentation['methodology'] as $line)<li>{{ $line }}</li>@endforeach
</ul>
@if ($presentation['revision'] ?? null)
    <p @class(['mt-2 text-sm text-slate-600' => ! $pdf, 'muted' => $pdf])>Report revision {{ $presentation['revision']['id'] }}, fixed on {{ $presentation['revision']['fixed_on'] }}. The web page and the PDF show this same stored analysis.</p>
@endif
@include('prospects.partials.freshness', ['freshness' => $presentation['freshness'], 'pdf' => $pdf])
@if ($presentation['keyword_inventory']['set_aside'] !== [])
    <h3 @class(['mt-4 text-lg font-semibold text-slate-950' => ! $pdf])>Search research not shown as opportunities</h3>
    <p @class(['mt-1 text-sm text-slate-600' => ! $pdf, 'muted' => $pdf])>Kept so you can check them. “Not assessed” means I did not judge the search; it does not mean it is irrelevant.</p>
    @foreach ($presentation['keyword_inventory']['set_aside'] as $group => $terms)
        <p @class(['mt-2 text-sm text-slate-700' => ! $pdf]) @if ($pdf) style="font-size: 8.5px;" @endif><strong>{{ $group }} ({{ count($terms) }}):</strong> {{ implode('; ', $terms) }}</p>
    @endforeach
@endif
@if ($presentation['coverage'] !== [])
    <h3 @class(['mt-4 text-lg font-semibold text-slate-950' => ! $pdf])>Profile fields checked</h3>
    <div @class(['overflow-x-auto' => ! $pdf]) @if (! $pdf) tabindex="0" role="region" aria-label="Profile fields checked" @endif>
    <table @class(['mt-2 min-w-full text-left text-sm' => ! $pdf])>
        <thead><tr @class(['border-b border-slate-200 text-slate-600' => ! $pdf])><th>Section</th><th>Checked</th><th>Seen</th><th>Not found</th><th>Not readable</th></tr></thead>
        <tbody>
            @foreach ($presentation['coverage'] as $section)
                <tr @class(['border-b border-slate-100' => ! $pdf])><td @class(['py-1 pr-3' => ! $pdf])>{{ $section['section'] }}</td><td>{{ $section['checked'] }}</td><td>{{ $section['seen'] }}</td><td>{{ $section['not_found'] }}</td><td>{{ $section['not_readable'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
    </div>
@endif
@if ($report->audit_mode === 'connected' && data_get($report->source_comparison, 'sources'))
    @foreach (data_get($report->source_comparison, 'sources', []) as $source)
        <p @class(['mt-1 text-sm text-slate-700' => ! $pdf])><strong>{{ $source['name'] }}</strong> — {{ str_replace('_', ' ', $source['status']) }}</p>
    @endforeach
@endif
