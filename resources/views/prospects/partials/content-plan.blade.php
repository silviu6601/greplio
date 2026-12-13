@if ($presentation['content_overview'] ?? [])
    <h3 @class(['mt-4 text-lg font-semibold text-slate-950' => ! $pdf])>What I know about your photos and posts</h3>
    <table @class(['mt-2 w-full text-left text-sm' => ! $pdf])>
        @foreach ($presentation['content_overview'] as $row)
            <tr @class(['border-b border-slate-100' => ! $pdf])><td @class(['py-1 pr-3 text-slate-600' => ! $pdf])>{{ $row['label'] }}</td><td @class(['py-1' => ! $pdf])><strong>{{ $row['value'] }}</strong></td></tr>
        @endforeach
    </table>
@endif
@if ($presentation['post_drafts'] ?? [])
    <h3 @class(['mt-4 text-lg font-semibold text-slate-950' => ! $pdf])>Google post draft for your approval</h3>
    @foreach ($presentation['post_drafts'] as $post)
        <div @class(['mt-2 rounded-xl border border-slate-200 p-3 text-base leading-6 text-slate-800' => ! $pdf, 'recommendation' => $pdf])>
            <p>{{ $post['text'] }}</p>
            @if ($post['english'])<p @class(['mt-1 text-sm text-slate-600' => ! $pdf, 'muted' => $pdf])>In English: {{ $post['english'] }}</p>@endif
            <p @class(['mt-1 text-sm text-slate-600' => ! $pdf, 'muted' => $pdf])>{{ $post['basis'] }} Check the address is right, add a photo you took, then publish it on Google yourself.</p>
            @if ($post['confirm'] ?? null)<p @class(['mt-1 text-sm font-semibold text-amber-800' => ! $pdf, 'muted' => $pdf])><strong>{{ $post['confirm'] }}</strong></p>@endif
        </div>
    @endforeach
@endif
