<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20F — Real End-to-End 5-Location Run</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1240px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 24px; margin: 0 0 6px; }
        .lede { margin: 0 0 16px; color: #374151; font-size: 14px; }
        .notice { background: #fffbeb; border: 1px solid #fde68a; color: #78350f; border-radius: 10px; padding: 12px 14px; margin-bottom: 20px; font-size: 14px; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin-bottom: 22px; font-size: 13px; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #1d4ed8; color: #fff; }
        .grid { padding: 16px 18px; display: grid; gap: 12px 24px; grid-template-columns: repeat(2, minmax(0, 1fr)); font-size: 13px; }
        .full { grid-column: 1 / -1; }
        .label { color: #6b7280; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 3px; }
        .copybox { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; white-space: pre-wrap; font-size: 13px; max-height: 220px; overflow: auto; }
        .imagebox { border: 1px dashed #d1d5db; border-radius: 8px; background: #f9fafb; padding: 10px; text-align: center; }
        .imagebox img { max-width: 100%; max-height: 560px; }
        .pill { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; }
        .pill.ok { background: #dcfce7; color: #166534; }
        ul { margin: 4px 0 0; padding-left: 18px; }
        .footer { margin-top: 18px; font-size: 13px; color: #6b7280; }
        @media (max-width: 900px) { .grid { grid-template-columns: 1fr; } h1 { font-size: 20px; } }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20F — REAL END-TO-END 5-LOCATION POSTS</h1>
        <p class="lede">Real copy through GreplioAiRouter + real Step20E semantic-hook image pipeline. Everything is DRAFT / PENDING APPROVAL.</p>
        <div class="notice"><strong>No publication.</strong> Google Posts remain drafts; images attached only after the semantic-hook gate passed.</div>
        <div class="meta">
            <span><strong>User:</strong> tomtoe6600@gmail.com (id 4)</span>
            <span><strong>Tenant:</strong> 49d2c5a6-157a-406a-a547-84cc376fd2c8</span>
            <span><strong>Marker:</strong> STEP20F_REAL_END_TO_END_20260904</span>
            <span><strong>Text:</strong> deepseek / deepseek-v4-flash</span>
            <span><strong>Image:</strong> gpt-image-2 high 1024×1024</span>
        </div>

        @forelse ($rows as $row)
            <article class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }} ({{ $row['language'] }})</h2>
                <div class="grid">
                    <div><div class="label">Topic</div>{{ $row['topic'] }}</div>
                    <div><div class="label">Status / Scheduled</div><span class="pill ok">{{ strtoupper($row['status']) }}</span> · {{ $row['scheduled_for'] }}</div>
                    <div class="full"><div class="label">Post copy (real, unchanged)</div><div class="copybox">{{ $row['copy'] }}</div></div>
                    <div><div class="label">Text provider / model / attempts</div>{{ $row['text_provider'] }} / {{ $row['text_model'] }} / {{ $row['text_attempts'] }}</div>
                    <div><div class="label">Image model / quality / attempts</div>{{ $row['image_model'] }} / {{ $row['image_quality'] }} / {{ $row['image_attempts'] }}</div>
                    <div class="full"><div class="label">Semantic kernel</div>
                        <ul>@foreach ($row['kernel'] as $key => $value)<li><strong>{{ $key }}:</strong> {{ is_array($value) ? implode(' · ', $value) : $value }}</li>@endforeach</ul>
                    </div>
                    <div><div class="label">Primary visual hook</div>{{ $row['visual_hook']['PRIMARY_VISUAL_HOOK'] ?? '—' }}</div>
                    <div><div class="label">Representation mode</div>{{ $row['mode'] ?: '—' }}</div>
                    <div><div class="label">Unique visual idea</div>{{ $row['unique_idea'] ?: '—' }}</div>
                    <div><div class="label">Selected concept</div>{{ $row['concept']['title'] ?? '—' }}</div>
                    <div class="full"><div class="label">Gate</div>
                        relevance: {{ data_get($row['gate'], 'topic_relevance', '—') }} ·
                        anchors: {{ data_get($row['gate'], 'semantic_anchor_coverage', '—') }} ·
                        interchangeability: {{ data_get($row['gate'], 'interchangeability', '—') }} ·
                        cliché: {{ data_get($row['gate'], 'stock_photo_cliche') ? 'YES' : 'NO' }} ·
                        risk: {{ data_get($row['gate'], 'business_reality_risk', '—') }} ·
                        publishable: {{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}
                    </div>
                    @if ($row['visible_evidence'])
                        <div class="full"><div class="label">Visible evidence (actual pixels)</div><ul>@foreach ($row['visible_evidence'] as $e)<li>{{ $e }}</li>@endforeach</ul></div>
                    @endif
                    <div class="full"><div class="label">Final image</div>
                        <div class="imagebox">
                            @if ($row['image_url'])<img src="{{ $row['image_url'] }}" alt="Final image post {{ $row['post_id'] }}">@else<em>No image attached.</em>@endif
                        </div>
                    </div>
                </div>
            </article>
        @empty
            <div class="notice">No Step 20F posts yet.</div>
        @endforelse
        <p class="footer">Deterministic render from persisted records. No provider calls on page render.</p>
    </main>
</body>
</html>
