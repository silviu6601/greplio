<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20N Real M.3 Production Review PDF</title>
    <style>
        @page { size: A4; margin: 8mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
        .page { page-break-after: always; height: 270mm; overflow: hidden; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 13px; margin: 0 0 4px; color: #15803d; }
        .meta { font-size: 9px; color: #4b5563; margin-bottom: 6px; }
        .label { font-size: 8px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin: 6px 0 2px; }
        .copy { white-space: pre-wrap; background: #f3f4f6; border: 1px solid #e5e7eb; border-radius: 6px; padding: 7px 9px; font-size: 10.5px; line-height: 1.45; margin: 0; }
        .pill { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; padding: 5px 8px; font-size: 10.5px; font-weight: 700; display: inline-block; }
        img { max-width: 100%; max-height: 150mm; display: block; margin: 5px auto 0; border: 1px solid #d1d5db; border-radius: 8px; }
    </style>
</head>
<body>
    @foreach ($rows as $row)
        <section class="page">
            <h1>{{ $row['location_name'] }}</h1>
            <h2>Google Post draft — post {{ $row['post_id'] }}</h2>
            <p class="meta">Scheduled {{ $row['scheduled_for'] ?: '—' }} · {{ $row['language_code'] }} · {{ $row['business_category'] }} · DRAFT / PENDING APPROVAL</p>
            <div class="label">Post copy</div>
            <div class="copy">{{ $row['post_text'] }}</div>
            <div class="label">Visual theme</div>
            <div><span class="pill">{{ $row['category_context'] }} — {{ $row['primary_post_theme'] }}</span></div>
            @if ($row['image_url'])
                <img src="{{ $row['image_url'] }}" alt="Final image post {{ $row['post_id'] }}">
            @endif
        </section>
    @endforeach
</body>
</html>
