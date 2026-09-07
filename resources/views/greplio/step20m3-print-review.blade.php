<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20M.3 Theme-First Human Review PDF</title>
    <style>
        @page { size: A4; margin: 8mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
        .page { page-break-after: always; height: 265mm; overflow: hidden; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 13px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 0 0 4px; color: #b45309; }
        .sub { color: #4b5563; font-size: 8px; margin-bottom: 4px; }
        .label { font-size: 7px; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin: 3px 0 1px; }
        .copy, pre.prompt { white-space: pre-wrap; background: #f3f4f6; border: 1px solid #e5e7eb; border-radius: 5px; padding: 3px 6px; font-size: 7px; margin: 0; line-height: 1.2; }
        .pill { background: #fffbeb; border: 1px solid #fde68a; border-radius: 5px; padding: 3px 6px; font-size: 8.5px; font-weight: 700; }
        pre.prompt { line-height: 1.15; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .pair { display: grid; grid-template-columns: 1fr 1fr; gap: 5px; margin-top: 3px; }
        img { max-width: 100%; max-height: 82px; display: block; margin: 3px auto 0; border: 1px solid #d1d5db; border-radius: 5px; }
        .facts { font-size: 6.5px; margin-top: 3px; color: #374151; }
        .checks { margin-top: 4px; padding: 3px 6px; border: 1px dashed #9ca3af; border-radius: 5px; font-size: 6.3px; line-height: 1.3; }
        .checks b { font-size: 7px; }
    </style>
</head>
<body>
    @foreach ($rows as $row)
        <section class="page">
            <h1>STEP 20M.3 — THEME-FIRST PHOTOGRAPHIC HIERARCHY · HUMAN REVIEW</h1>
            <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
            <p class="sub">{{ $row['prompt_version'] }} · generated {{ $row['generated_at'] ?: '—' }} · SHA256 {{ $row['image_sha256'] ?: '—' }}</p>
            <div class="label">Google Post — full exact text</div>
            <div class="copy">{{ $row['post_text'] }}</div>
            <div class="label">Original category (canonical GBP primary category)</div>
            <div class="copy">{{ $row['business_category'] ?: '—' }}</div>
            <div class="label">CATEGORY_CONTEXT (secondary supporting context)</div>
            <div class="pill">{{ $row['category_context'] ?: '—' }}</div>
            <div class="label">PRIMARY_POST_THEME (must drive the main subject/action)</div>
            <div class="pill">{{ $row['primary_post_theme'] ?: '—' }}</div>
            <div class="label">Exact image prompt</div>
            <pre class="prompt">{{ $row['exact_prompt'] }}</pre>
            <div class="facts">
                Theme {{ $row['theme_source'] ?: 'primary_post_theme_generator' }} ({{ $row['theme_provider'] ?: '—' }} / {{ $row['theme_model'] ?: '—' }}, {{ $row['theme_calls'] }} call(s)) ·
                Image {{ $row['model'] }} {{ $row['quality'] }} {{ $row['size'] }}
            </div>
            <div class="pair">
                <div>
                    <div class="label">M.2 IMAGE (previous)</div>
                    @if ($row['m2_image_url'])
                        <img src="{{ $row['m2_image_url'] }}" alt="Step 20M.2 candidate post {{ $row['post_id'] }}">
                    @else
                        <div class="copy">Not generated.</div>
                    @endif
                </div>
                <div>
                    <div class="label">M.3 IMAGE (theme-first)</div>
                    @if ($row['image_url'])
                        <img src="{{ $row['image_url'] }}" alt="Step 20M.3 candidate post {{ $row['post_id'] }}">
                    @else
                        <div class="copy">Not generated.</div>
                    @endif
                </div>
            </div>
            <div class="checks">
                <b>HUMAN REVIEW (do not auto-fill):</b><br>
                PRIMARY THEME IS MAIN SUBJECT/ACTION: YES / NO / REVIEW<br>
                CATEGORY IS SECONDARY: YES / NO / REVIEW<br>
                RELEVANT: YES / NO / REVIEW<br>
                PREMIUM PHOTO: YES / NO / REVIEW<br>
                CONSUMER-SIDE: YES / NO / REVIEW<br>
                TOO GENERIC: YES / NO / REVIEW<br>
                TOO BUSINESS-SPECIFIC: YES / NO / REVIEW<br>
                WOULD PUBLISH: YES / NO / REVIEW
            </div>
        </section>
    @endforeach
</body>
</html>
