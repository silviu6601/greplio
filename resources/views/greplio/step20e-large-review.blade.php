<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20E — Large Review post {{ $row['post_id'] }}</title>
    <style>
        body { margin: 0; background: #111827; color: #f9fafb; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        .wrap { max-width: 1280px; margin: 0 auto; padding: 24px 16px 60px; }
        h1 { font-size: 24px; margin: 0 0 4px; }
        .sub { color: #9ca3af; font-size: 14px; margin-bottom: 18px; }
        .imgframe { background: #000; border-radius: 12px; overflow: hidden; text-align: center; }
        .imgframe img { max-width: 100%; max-height: 1100px; display: block; margin: 0 auto; }
        .meta { display: grid; grid-template-columns: repeat(2, minmax(0,1fr)); gap: 10px 26px; margin-top: 18px; font-size: 14px; background: #1f2937; border-radius: 12px; padding: 16px 18px; }
        .full { grid-column: 1 / -1; }
        .k { color: #9ca3af; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; }
        .copy { white-space: pre-wrap; background: #1f2937; border-radius: 12px; padding: 12px 14px; margin-top: 12px; font-size: 13px; color: #d1d5db; }
        @media (max-width: 800px) { .meta { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h1>
        <p class="sub">Step 20E large visual review · representation mode: {{ $row['mode'] ?: '—' }} · status: {{ $row['status'] }}</p>
        <div class="imgframe">
            @if ($row['accepted'] && $row['new_image_url'])
                <img src="{{ $row['new_image_url'] }}" alt="Step 20E candidate post {{ $row['post_id'] }}">
            @elseif ($row['new_image_url'])
                <img src="{{ $row['new_image_url'] }}" alt="Current image post {{ $row['post_id'] }}">
            @else
                <p style="padding:80px;">No image.</p>
            @endif
        </div>
        <div class="meta">
            <div><div class="k">Unique visual idea</div>{{ $row['unique_idea'] ?: '—' }}</div>
            <div><div class="k">Visual hook</div>{{ $row['visual_hook']['PRIMARY_VISUAL_HOOK'] ?? '—' }}</div>
            <div class="full"><div class="k">Post copy</div><div class="copy">{{ $row['copy'] }}</div></div>
            <div class="full"><div class="k">Judge gate</div>
                hook visible: {{ data_get($row['gate'], 'semantic_hook_visible') ? 'YES' : 'NO' }} ·
                anchors: {{ data_get($row['gate'], 'semantic_anchor_coverage', '—') }} ·
                alignment: {{ data_get($row['gate'], 'semantic_alignment', '—') }} ·
                interchangeability: {{ data_get($row['gate'], 'interchangeability', '—') }} ·
                cliché: {{ data_get($row['gate'], 'stock_photo_cliche') ? 'YES' : 'NO' }} ·
                risk: {{ data_get($row['gate'], 'business_reality_risk', '—') }} ·
                aesthetic: {{ data_get($row['gate'], 'aesthetic_quality', '—') }} ·
                publishable: {{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}
            </div>
            @if ($row['visible_evidence'])
                <div class="full"><div class="k">Visible evidence</div><ul>@foreach ($row['visible_evidence'] as $e)<li>{{ $e }}</li>@endforeach</ul></div>
            @endif
        </div>
    </main>
</body>
</html>
