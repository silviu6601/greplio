<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20G — Premium Abstract Review PDF</title>
    <style>
        @page { size: A4; margin: 12mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 19px; margin: 0 0 4px; }
        h2 { font-size: 15px; margin: 0 0 8px; color: #1d4ed8; }
        .sub { color: #4b5563; font-size: 12px; margin-bottom: 10px; }
        .copy { white-space: pre-wrap; background: #f3f4f6; border: 1px solid #e5e7eb; border-radius: 8px; padding: 9px 12px; font-size: 12px; }
        img { max-width: 100%; max-height: 440px; display: block; margin: 10px auto 0; border: 1px solid #d1d5db; border-radius: 8px; }
        .facts { font-size: 11px; margin-top: 9px; color: #374151; }
        .facts b { color: #111827; }
    </style>
</head>
<body>
    @foreach ($rows as $row)
        <section class="page">
            <h1>STEP 20G — PREMIUM ABSTRACT / BRANDED-EDITORIAL</h1>
            <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
            <p class="sub">{{ $row['topic'] }} · {{ $row['motif_family'] }} · {{ $row['style_family'] }} · abstraction {{ $row['abstraction_level'] }}</p>
            <div class="copy">{{ $row['copy'] }}</div>
            <div class="facts">
                <b>Unique idea:</b> {{ $row['unique_idea'] ?: '—' }}<br>
                <b>Headline (deterministic):</b> {{ $row['headline'] ?: '—' }}<br>
                <b>Gate:</b> cue {{ data_get($row['gate'], 'topic_cue_visible') ? 'YES' : 'NO' }} · premium {{ data_get($row['gate'], 'premium_visual_quality') ? 'YES' : 'NO' }} · agency {{ data_get($row['gate'], 'agency_delivery_quality') ? 'YES' : 'NO' }} · overdesigned {{ data_get($row['gate'], 'overdesigned') ? 'YES' : 'NO' }} · risk {{ data_get($row['gate'], 'business_reality_risk', '—') }} · publishable {{ data_get($row['gate'], 'customer_publishable') ? 'YES' : 'NO' }}
            </div>
            @if ($row['background_url'])<img src="{{ $row['background_url'] }}" alt="Background">@endif
            @if ($row['final_image_url'])<img src="{{ $row['final_image_url'] }}" alt="Final composite">@endif
        </section>
    @endforeach
</body>
</html>
