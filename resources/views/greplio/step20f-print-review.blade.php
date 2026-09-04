<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20F — Review PDF</title>
    <style>
        @page { size: A4; margin: 12mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        h2 { font-size: 15px; margin: 0 0 10px; color: #1d4ed8; }
        .sub { color: #4b5563; font-size: 12px; margin-bottom: 12px; }
        .copy { white-space: pre-wrap; background: #f3f4f6; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; font-size: 12px; }
        img.final { max-width: 100%; max-height: 420px; display: block; margin: 12px auto 0; border: 1px solid #d1d5db; border-radius: 8px; }
        .facts { font-size: 11px; margin-top: 10px; color: #374151; }
        .facts b { color: #111827; }
    </style>
</head>
<body>
    @foreach ($rows as $row)
        <section class="page">
            <h1>STEP 20F — REAL END-TO-END RUN</h1>
            <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
            <p class="sub">{{ $row['topic'] }} · {{ strtoupper($row['language']) }} · {{ $row['status'] }} · scheduled {{ $row['scheduled_for'] }}</p>
            <div class="copy">{{ $row['copy'] }}</div>
            <div class="facts">
                <b>Visual semantic hook:</b> {{ $row['visual_hook']['PRIMARY_VISUAL_HOOK'] ?? '—' }}<br>
                <b>Representation mode:</b> {{ $row['mode'] ?: '—' }} · <b>Unique idea:</b> {{ $row['unique_idea'] ?: '—' }}<br>
                <b>Gate:</b> relevance {{ data_get($row['gate'], 'topic_relevance', '—') }} · anchors {{ data_get($row['gate'], 'semantic_anchor_coverage', '—') }} · interchangeability {{ data_get($row['gate'], 'interchangeability', '—') }} · cliché {{ data_get($row['gate'], 'stock_photo_cliche') ? 'YES' : 'NO' }} · risk {{ data_get($row['gate'], 'business_reality_risk', '—') }} · publishable {{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}
            </div>
            @if ($row['image_url'])
                <img class="final" src="{{ $row['image_url'] }}" alt="Final image">
            @endif
        </section>
    @endforeach
</body>
</html>
