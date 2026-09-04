<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20E — Semantic-Hook Visual System Review</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1240px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 24px; margin: 0 0 6px; }
        .lede { margin: 0 0 16px; color: #374151; font-size: 14px; }
        .notice { background: #fef2f2; border: 1px solid #fecaca; color: #7f1d1d; border-radius: 10px; padding: 12px 14px; margin-bottom: 20px; font-size: 14px; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin-bottom: 22px; font-size: 13px; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #1d4ed8; color: #fff; }
        .grid { padding: 16px 18px; display: grid; gap: 12px 24px; grid-template-columns: repeat(2, minmax(0, 1fr)); font-size: 13px; }
        .full { grid-column: 1 / -1; }
        .label { color: #6b7280; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 3px; }
        .copybox { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; white-space: pre-wrap; font-size: 13px; max-height: 160px; overflow: auto; }
        .compare { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .imagebox { border: 1px dashed #d1d5db; border-radius: 8px; background: #f9fafb; padding: 10px; text-align: center; font-size: 12px; color: #6b7280; }
        .imagebox img { max-width: 100%; max-height: 430px; }
        .imagebox strong { display: block; margin-bottom: 6px; color: #111827; font-size: 13px; }
        .pill { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; }
        .pill.ok { background: #dcfce7; color: #166534; }
        .pill.warn { background: #fef3c7; color: #92400e; }
        .pill.bad { background: #fee2e2; color: #991b1b; }
        ul { margin: 4px 0 0; padding-left: 18px; }
        a.contact { color: #1d4ed8; text-decoration: underline; font-size: 14px; }
        .footer { margin-top: 18px; font-size: 13px; color: #6b7280; }
        @media (max-width: 900px) {
            .grid, .compare { grid-template-columns: 1fr; }
            h1 { font-size: 20px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20E — SEMANTIC-HOOK VISUAL SYSTEM V1</h1>
        <p class="lede">Human review of the Step 20D five-image set was FAIL (beautiful but interchangeable). This gallery compares STEP20D FAILED vs STEP20E NEW candidates.</p>
        <div class="notice">
            <strong>Human verdict on Step 20D:</strong> 0/5 accepted, 5/5 automated accepts — evaluator over-rewarded attractive photography/people/low risk and under-weighted exact-post visual meaning.
            Nothing here is published; all posts remain drafts.
        </div>
        <div class="meta">
            <span><strong>New rule:</strong> every image must carry a distinctive VISUAL SEMANTIC HOOK tied to the exact post</span>
            <span><strong>Modes:</strong> REAL_MEDIA · PHOTOREAL_EDITORIAL · EDITORIAL_ILLUSTRATION · MACRO_DETAIL · BRANDED_GRAPHIC · NO_IMAGE</span>
        </div>
        <a class="contact" href="{{ $contactSheetUrl }}" target="_blank" rel="noopener">Open full-width comparison contact sheet</a>

        @forelse ($rows as $row)
            <article class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
                <div class="grid">
                    <div class="full"><div class="label">Post copy (unchanged)</div><div class="copybox">{{ $row['copy'] }}</div></div>
                    <div class="full"><div class="label">Semantic kernel</div>
                        <ul>
                            @foreach ($row['kernel'] as $key => $value)
                                <li><strong>{{ $key }}:</strong> {{ is_array($value) ? implode(' · ', $value) : $value }}</li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="full"><div class="label">Visual semantic hook</div>
                        <strong>{{ $row['visual_hook']['PRIMARY_VISUAL_HOOK'] ?? '—' }}</strong>
                        <ul>
                            @foreach (($row['visual_hook']['MUST_BE_VISIBLE'] ?? []) as $must)
                                <li>must be visible: {{ $must }}</li>
                            @endforeach
                        </ul>
                    </div>
                    <div><div class="label">Representation mode</div>{{ $row['mode'] ?: '—' }} <br><small>{{ $row['mode_plan']['reason'] ?? '' }}</small></div>
                    <div><div class="label">Unique visual idea</div>{{ $row['unique_idea'] ?: '—' }}</div>
                    <div><div class="label">Status</div>
                        @if ($row['accepted'])
                            <span class="pill ok">STEP20E ACCEPTED</span>
                        @else
                            <span class="pill warn">{{ strtoupper($row['status']) }} — old image retained</span>
                        @endif
                        <div style="color:#6b7280;margin-top:4px;">{{ $row['reason'] }}</div>
                    </div>
                    <div><div class="label">Gate</div>
                        hook visible: {{ data_get($row['gate'], 'semantic_hook_visible') ? 'YES' : 'NO' }} ·
                        anchors: {{ data_get($row['gate'], 'semantic_anchor_coverage', '—') }} ·
                        interchangeability: {{ data_get($row['gate'], 'interchangeability', '—') }} ·
                        cliché: {{ data_get($row['gate'], 'stock_photo_cliche') ? 'YES' : 'NO' }} ·
                        risk: {{ data_get($row['gate'], 'business_reality_risk', '—') }} ·
                        publishable: {{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}
                    </div>
                    @if ($row['visible_evidence'])
                        <div class="full"><div class="label">Visible evidence (judge)</div><ul>@foreach ($row['visible_evidence'] as $e)<li>{{ $e }}</li>@endforeach</ul></div>
                    @endif
                    <div class="full"><div class="label">STEP20D FAILED vs STEP20E NEW</div>
                        <div class="compare">
                            <div class="imagebox"><strong>STEP20D (human FAIL)</strong>
                                @if ($row['old_image_url'])<img src="{{ $row['old_image_url'] }}" alt="Step 20D image post {{ $row['post_id'] }}">@else<em>No Step 20D image on record.</em>@endif
                            </div>
                            <div class="imagebox"><strong>STEP20E NEW</strong>
                                @if ($row['accepted'] && $row['new_image_url'])<img src="{{ $row['new_image_url'] }}" alt="Step 20E image post {{ $row['post_id'] }}">@else<em>No Step 20E candidate attached.</em>@endif
                            </div>
                        </div>
                    </div>
                    <div class="full"><a class="contact" href="{{ $row['large_url'] }}" target="_blank" rel="noopener">Open large individual review (post {{ $row['post_id'] }})</a></div>
                </div>
            </article>
        @empty
            <div class="notice">No Step 20E rows yet.</div>
        @endforelse
        <p class="footer">Deterministic render from persisted post metadata. No AI/provider calls on page render.</p>
    </main>
</body>
</html>
