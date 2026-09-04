<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20G — Premium Abstract / Branded Editorial Review</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1280px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 24px; margin: 0 0 6px; }
        .lede { margin: 0 0 14px; color: #374151; font-size: 14px; }
        .notice { background: #fef2f2; border: 1px solid #fecaca; color: #7f1d1d; border-radius: 10px; padding: 12px 14px; margin-bottom: 18px; font-size: 14px; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin-bottom: 20px; font-size: 13px; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #1d4ed8; color: #fff; }
        .grid { padding: 16px 18px; display: grid; gap: 12px 22px; grid-template-columns: repeat(2, minmax(0,1fr)); font-size: 13px; }
        .full { grid-column: 1 / -1; }
        .label { color: #6b7280; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 3px; }
        .copybox { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; white-space: pre-wrap; font-size: 13px; max-height: 180px; overflow: auto; }
        .compare { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .imagebox { border: 1px dashed #d1d5db; border-radius: 8px; background: #f9fafb; padding: 8px; text-align: center; font-size: 12px; color: #6b7280; }
        .imagebox img { max-width: 100%; max-height: 430px; }
        .imagebox strong { display: block; margin-bottom: 6px; color: #111827; }
        .pill { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; background: #dcfce7; color: #166534; }
        a.contact { color: #1d4ed8; text-decoration: underline; font-size: 14px; margin-right: 14px; }
        ul { margin: 4px 0 0; padding-left: 18px; }
        .footer { margin-top: 18px; font-size: 13px; color: #6b7280; }
        @media (max-width: 900px) { .grid, .compare { grid-template-columns: 1fr; } h1 { font-size: 20px; } }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20G — PREMIUM ABSTRACT / BRANDED-EDITORIAL SYSTEM V1</h1>
        <p class="lede">Step 20F was human-FAILED (repetitive, too photographic, weak brand distinction). Step 20G replaces scene recreation with premium conceptual/branded-editorial creative. Nothing is published.</p>
        <div class="notice"><strong>Step 20F human review: FAIL</strong> — visually repetitive hospitality/table scenes, still too photographic, stock/editorial feel, insufficient brand distinction.</div>
        <div class="meta">
            <span><strong>Visual priority:</strong> customer/approved real media → approved location/business media → PREMIUM_BRANDED_EDITORIAL → PREMIUM_CONCEPTUAL → NO_IMAGE</span>
            <span><strong>People:</strong> optional, never default</span>
            <span><strong>AI text:</strong> 0 (typography is deterministic)</span>
        </div>
        <a class="contact" href="{{ $fVsGUrl }}" target="_blank" rel="noopener">STEP20F vs STEP20G contact sheet</a>
        <a class="contact" href="{{ $aVsBUrl }}" target="_blank" rel="noopener">STEP20G no-text vs headline contact sheet</a>

        @forelse ($rows as $row)
            <article class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }} ({{ $row['language'] }})</h2>
                <div class="grid">
                    <div class="full"><div class="label">Post copy (unchanged from Step 20F)</div><div class="copybox">{{ $row['copy'] }}</div></div>
                    <div><div class="label">Topic</div>{{ $row['topic'] }}</div>
                    <div><div class="label">Status</div><span class="pill">DRAFT</span> · accepted: {{ $row['accepted'] ? 'YES' : 'NO' }}</div>
                    <div><div class="label">Motif family / style family</div>{{ $row['motif_family'] }} · {{ $row['style_family'] }}</div>
                    <div><div class="label">Abstraction / text-safe area</div>{{ $row['abstraction_level'] }} · {{ $row['text_safe_area'] }}</div>
                    <div><div class="label">Deterministic headline</div>{{ $row['headline'] ?: '—' }}</div>
                    <div><div class="label">Unique visual idea</div>{{ $row['unique_idea'] ?: '—' }}</div>
                    <div><div class="label">Gate</div>
                        cue: {{ data_get($row['gate'], 'topic_cue_visible') ? 'YES' : 'NO' }} ·
                        relevance: {{ data_get($row['gate'], 'semantic_relevance', '—') }} ·
                        premium: {{ data_get($row['gate'], 'premium_visual_quality') ? 'YES' : 'NO' }} ·
                        agency: {{ data_get($row['gate'], 'agency_delivery_quality') ? 'YES' : 'NO' }} ·
                        overdesigned: {{ data_get($row['gate'], 'overdesigned') ? 'YES' : 'NO' }} ·
                        template: {{ data_get($row['gate'], 'template_like') ? 'YES' : 'NO' }} ·
                        random: {{ data_get($row['gate'], 'random_abstract_art') ? 'YES' : 'NO' }} ·
                        fake reality: {{ data_get($row['gate'], 'fake_business_reality') ? 'YES' : 'NO' }} ·
                        risk: {{ data_get($row['gate'], 'business_reality_risk', '—') }} ·
                        publishable: {{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}
                    </div>
                    @if ($row['visible_evidence'])
                        <div class="full"><div class="label">Visible evidence (actual pixels)</div><ul>@foreach ($row['visible_evidence'] as $e)<li>{{ $e }}</li>@endforeach</ul></div>
                    @endif
                    <div class="full"><div class="label">STEP20F vs STEP20G background vs composite A/B</div>
                        <div class="compare">
                            <div class="imagebox"><strong>STEP20F (human FAIL)</strong>@if ($row['step20f_image_url'])<img src="{{ $row['step20f_image_url'] }}" alt="Step 20F">@else<em>no evidence</em>@endif</div>
                            <div class="imagebox"><strong>STEP20G background (no text)</strong>@if ($row['background_url'])<img src="{{ $row['background_url'] }}" alt="Step 20G background">@else<em>none</em>@endif</div>
                            <div class="imagebox"><strong>STEP20G final composite (headline)</strong>@if ($row['final_image_url'])<img src="{{ $row['final_image_url'] }}" alt="Step 20G composite">@else<em>none</em>@endif</div>
                        </div>
                    </div>
                </div>
            </article>
        @empty
            <div class="notice">No Step 20G rows yet.</div>
        @endforelse
        <p class="footer">Deterministic render from persisted metadata; no provider calls on render. Blind-match audit for the abstract set was 2/5 — flagged for human review.</p>
    </main>
</body>
</html>
