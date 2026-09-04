<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20D — Truth-Constrained Visual Synthesis Review</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1180px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 24px; margin: 0 0 6px; }
        .lede { margin: 0 0 16px; color: #374151; font-size: 14px; }
        .notice { background: #fffbeb; border: 1px solid #fde68a; color: #78350f; border-radius: 10px; padding: 12px 14px; margin-bottom: 20px; font-size: 14px; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin-bottom: 22px; font-size: 13px; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #1d4ed8; color: #fff; }
        .grid { padding: 16px 18px; display: grid; gap: 12px 24px; grid-template-columns: repeat(2, minmax(0, 1fr)); font-size: 13px; }
        .grid .full { grid-column: 1 / -1; }
        .grid .label { color: #6b7280; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 3px; }
        .copybox { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; white-space: pre-wrap; font-size: 13px; max-height: 180px; overflow: auto; }
        .compare { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .imagebox { border: 1px dashed #d1d5db; border-radius: 8px; background: #f9fafb; padding: 10px; text-align: center; font-size: 12px; color: #6b7280; }
        .imagebox img { max-width: 100%; max-height: 430px; }
        .imagebox strong { display: block; margin-bottom: 6px; color: #111827; font-size: 13px; }
        .pill { display: inline-block; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; }
        .pill.ok { background: #dcfce7; color: #166534; }
        .pill.warn { background: #fef3c7; color: #92400e; }
        .pill.bad { background: #fee2e2; color: #991b1b; }
        .kernellist { list-style: none; margin: 4px 0 0; padding: 0; }
        .kernellist li { margin-bottom: 3px; }
        .status.ok { color: #047857; }
        .status.warn { color: #b45309; }
        .status.bad { color: #b91c1c; }
        a.contact { color: #1d4ed8; text-decoration: underline; font-size: 14px; }
        .footer { margin-top: 18px; font-size: 13px; color: #6b7280; }
        @media (max-width: 860px) {
            .grid, .compare { grid-template-columns: 1fr; }
            h1 { font-size: 20px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20D — TRUTH-CONSTRAINED VISUAL SYNTHESIS V1</h1>
        <p class="lede">Internal old-vs-new review aid for the five existing pilot drafts. Nothing is published to Google; post copy is unchanged.</p>
        <div class="notice">
            <strong>Review note:</strong> OLD = previously attached image (preserved as evidence). NEW = Step 20D candidate attached only after the
            multi-stage pixel gate passed (STRONG relevance, LOW reality risk, aesthetic &ge; 8, customer-publishable YES).
        </div>
        <div class="meta">
            <span><strong>Pipeline:</strong> semantic kernel &rarr; truth envelope &rarr; specificity budget &rarr; visual DNA &rarr; 3 textual concepts &rarr; gpt-image-2 (max 2) &rarr; multi-stage pixel gate</span>
            <span><strong>Posts:</strong> 4207 &middot; 4208 &middot; 4209 &middot; 4210 &middot; 4211</span>
            <span><strong>Google publications:</strong> 0</span>
        </div>
        <a class="contact" href="{{ $contactSheetUrl }}" target="_blank" rel="noopener">Open deterministic contact sheet (OLD row / NEW row)</a>

        @forelse ($rows as $row)
            <article class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
                <div class="grid">
                    <div class="full"><div class="label">Post copy (unchanged)</div><div class="copybox">{{ $row['copy'] }}</div></div>
                    <div class="full"><div class="label">Semantic kernel</div>
                        <ul class="kernellist">
                            @foreach ($row['kernel'] as $key => $value)
                                <li><strong>{{ $key }}:</strong> {{ is_array($value) ? implode(' · ', $value) : $value }}</li>
                            @endforeach
                        </ul>
                    </div>
                    <div><div class="label">Status</div>
                        @if ($row['accepted'])
                            <span class="pill ok">NEW CANDIDATE ACCEPTED</span>
                        @else
                            <span class="pill warn">{{ strtoupper($row['status']) }} — old image retained</span>
                        @endif
                        <div style="margin-top:4px;color:#6b7280;">reason: {{ $row['reason'] ?: '—' }}</div>
                    </div>
                    <div><div class="label">Calls</div>images generated: {{ $row['images_generated'] }} · attempts: {{ $row['attempts'] }} · rejected candidates: {{ $row['images_rejected'] }} · attempt records: {{ $row['attempt_count'] }}</div>
                    <div><div class="label">Selected concept</div>{{ $row['selected_concept']['title'] ?? '—' }}</div>
                    <div><div class="label">Semantic score source</div>{{ $row['semantic_score_source'] }}</div>
                    <div class="full"><div class="label">Gate (new candidate)</div>
                        <div class="grid" style="padding:0;">
                            <div>Semantic alignment: <strong>{{ data_get($row['gate'], 'semantic_alignment', '—') }}</strong></div>
                            <div>Topic relevance: <strong>{{ data_get($row['gate'], 'topic_relevance', '—') }}</strong></div>
                            <div>Aesthetic: <strong>{{ data_get($row['gate'], 'aesthetic_quality', '—') }}</strong></div>
                            <div>Composition: <strong>{{ data_get($row['gate'], 'composition_quality', '—') }}</strong></div>
                            <div>Professional marketing: <strong>{{ data_get($row['gate'], 'professional_marketing_quality', '—') }}</strong></div>
                            <div>Reality risk: <strong>{{ data_get($row['gate'], 'business_reality_risk', '—') }}</strong></div>
                            <div>Too generic: <strong>{{ data_get($row['gate'], 'too_generic') ? 'YES' : 'NO' }}</strong></div>
                            <div>Customer publishable: <strong>{{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}</strong></div>
                            <div>Google reality safety: <strong>{{ data_get($row['gate'], 'google_reality_safety', '—') }}</strong></div>
                            <div class="full">Reason codes: <code>{{ implode(', ', (array) data_get($row['gate'], 'reason_codes', [])) ?: '—' }}</code></div>
                        </div>
                    </div>
                    <div class="full"><div class="label">OLD vs NEW comparison</div>
                        <div class="compare">
                            <div class="imagebox">
                                <strong>OLD CURRENT IMAGE</strong>
                                @if ($row['old_image_url'])
                                    <img src="{{ $row['old_image_url'] }}" alt="Previous image for post {{ $row['post_id'] }}">
                                @else
                                    <em>No previous image on record.</em>
                                @endif
                            </div>
                            <div class="imagebox">
                                <strong>NEW TRUTH-CONSTRAINED CANDIDATE</strong>
                                @if ($row['accepted'] && $row['new_image_url'])
                                    <img src="{{ $row['new_image_url'] }}" alt="Step 20D candidate for post {{ $row['post_id'] }}">
                                @else
                                    <em>No new candidate attached (old image retained).</em>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </article>
        @empty
            <div class="notice">No Step 20D pilot rows found.</div>
        @endforelse
        <p class="footer">Generated deterministically from persisted post metadata. No AI or provider calls on page render. Signed routes only; unsigned requests return 403.</p>
    </main>
</body>
</html>
