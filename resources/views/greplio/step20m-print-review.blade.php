<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20M Category + Post Theme Human Review PDF</title>
    <style>
        @page { size: A4; margin: 8mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
        .page { page-break-after: always; height: 265mm; overflow: hidden; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 13px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 0 0 4px; color: #7c3aed; }
        .sub { color: #4b5563; font-size: 8px; margin-bottom: 4px; }
        .label { font-size: 7px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin: 3px 0 1px; }
        .copy, pre.prompt { white-space: pre-wrap; background: #f3f4f6; border: 1px solid #e5e7eb; border-radius: 5px; padding: 3px 6px; font-size: 7.5px; margin: 0; line-height: 1.25; }
        .pill { background: #f5f3ff; border: 1px solid #ddd6fe; border-radius: 5px; padding: 3px 6px; font-size: 9px; font-weight: 700; }
        pre.prompt { line-height: 1.2; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        img { max-width: 100%; max-height: 120px; display: block; margin: 3px auto 0; border: 1px solid #d1d5db; border-radius: 5px; }
        .facts { font-size: 6.8px; margin-top: 3px; color: #374151; }
        .checks { margin-top: 4px; padding: 3px 6px; border: 1px dashed #9ca3af; border-radius: 5px; font-size: 6.5px; line-height: 1.35; }
        .checks b { font-size: 7.5px; }
    </style>
</head>
<body>
    @foreach ($rows as $row)
        <section class="page">
            <h1>STEP 20M — CATEGORY + POST THEME PHOTO EXPERIMENT · HUMAN REVIEW</h1>
            <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
            <p class="sub">{{ $row['prompt_version'] }} · generated {{ $row['generated_at'] ?: '—' }} · SHA256 {{ $row['image_sha256'] ?: '—' }}</p>
            <div class="label">Google Post — full exact text</div>
            <div class="copy">{{ $row['post_text'] }}</div>
            <div class="label">Original category (canonical GBP primary category)</div>
            <div class="copy">{{ $row['business_category'] ?: '—' }}</div>
            <div class="label">CATEGORY_CONTEXT (normalized broad visual category — not a scene)</div>
            <div class="pill">{{ $row['category_context'] ?: '—' }}</div>
            <div class="label">POST_THEME (central communication message — not an object/scene)</div>
            <div class="pill">{{ $row['post_theme'] ?: '—' }}</div>
            <div class="label">Exact image prompt</div>
            <pre class="prompt">{{ $row['exact_prompt'] }}</pre>
            <div class="facts">
                Theme {{ $row['theme_provider'] ?: '—' }} / {{ $row['theme_model'] ?: '—' }} ({{ $row['theme_calls'] }} call(s)) ·
                Image {{ $row['model'] }} {{ $row['quality'] }} {{ $row['size'] }}
            </div>
            @if ($row['image_url'])
                <img src="{{ $row['image_url'] }}" alt="Step 20M raw candidate post {{ $row['post_id'] }}">
            @endif
            <div class="checks">
                <b>HUMAN REVIEW (do not auto-fill):</b><br>
                CATEGORY VISUALLY CLEAR: YES / NO / REVIEW<br>
                THEME VISUALLY CLEAR: YES / NO / REVIEW<br>
                RELEVANT TO POST: YES / NO / REVIEW<br>
                HIGH QUALITY: YES / NO / REVIEW<br>
                NATURAL PHOTO: YES / NO / REVIEW<br>
                TOO GENERIC: YES / NO / REVIEW<br>
                TOO SPECIFIC: YES / NO / REVIEW<br>
                COULD LOOK LIKE ACTUAL BUSINESS: YES / NO / REVIEW<br>
                FAKE STAFF: YES / NO<br>
                FAKE CUSTOMER/PATIENT: YES / NO<br>
                FAKE PREMISES: YES / NO<br>
                INVENTED PRODUCT/MENU ITEM: YES / NO<br>
                DISTINCTIVE LOCATION: YES / NO<br>
                WOULD YOU PUBLISH: YES / NO / REVIEW
            </div>
        </section>
    @endforeach
</body>
</html>
