<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20M — Category + Post Theme Experiment Review</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        header { background: #111827; color: #fff; padding: 18px 24px; }
        header h1 { margin: 0 0 4px; font-size: 18px; }
        header p { margin: 0; color: #d1d5db; font-size: 13px; }
        main { padding: 20px; max-width: 1240px; margin: 0 auto; }
        section.card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 20px; margin-bottom: 24px; }
        h2 { margin: 0 0 4px; font-size: 18px; color: #7c3aed; }
        .sub { color: #4b5563; font-size: 13px; margin: 0 0 12px; }
        .block { margin: 12px 0; }
        .label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 4px; }
        .copy, pre.prompt { white-space: pre-wrap; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; font-size: 13px; margin: 0; }
        .pill { background: #f5f3ff; border: 1px solid #ddd6fe; border-radius: 8px; padding: 10px 12px; font-size: 15px; font-weight: 600; }
        pre.prompt { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        img { max-width: 100%; max-height: 700px; display: block; margin: 10px 0 0; border: 1px solid #d1d5db; border-radius: 8px; }
        .facts { font-size: 12px; margin-top: 8px; color: #374151; }
        .facts b { color: #111827; }
        .checks { margin-top: 14px; padding: 12px; border: 1px dashed #9ca3af; border-radius: 8px; background: #fffbeb; font-size: 12px; line-height: 1.7; }
    </style>
</head>
<body>
    <header>
        <h1>STEP 20M — CATEGORY + POST THEME PHOTO EXPERIMENT V1</h1>
        <p>POST → CATEGORY_CONTEXT + POST_THEME → gpt-image-2 · raw review candidates · human review authoritative · nothing published</p>
    </header>
    <main>
        @foreach ($rows as $row)
            <section class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
                <p class="sub">{{ $row['prompt_version'] }} · {{ $row['generated_at'] ?: 'not yet generated' }}</p>
                <div class="block">
                    <div class="label">Google Post (full exact customer-facing text)</div>
                    <div class="copy">{{ $row['post_text'] }}</div>
                </div>
                <div class="block">
                    <div class="label">Original category (canonical GBP primary category)</div>
                    <div class="copy">{{ $row['business_category'] ?: '—' }}</div>
                </div>
                <div class="block">
                    <div class="label">CATEGORY_CONTEXT (normalized broad visual category — not a scene)</div>
                    <div class="pill">{{ $row['category_context'] ?: '—' }}</div>
                </div>
                <div class="block">
                    <div class="label">POST_THEME (central communication message — not an object/scene)</div>
                    <div class="pill">{{ $row['post_theme'] ?: '—' }}</div>
                </div>
                <div class="block">
                    <div class="label">Exact final gpt-image-2 prompt (category context + theme only)</div>
                    <pre class="prompt">{{ $row['exact_prompt'] ?: 'Run the Step 20M experiment to generate this prompt.' }}</pre>
                </div>
                <div class="facts">
                    <b>Theme model:</b> {{ $row['theme_provider'] ?: '—' }} / {{ $row['theme_model'] ?: '—' }} ({{ $row['theme_calls'] }} call(s)) ·
                    <b>Image:</b> {{ $row['model'] }} {{ $row['quality'] }} {{ $row['size'] }} ·
                    <b>SHA256:</b> {{ $row['image_sha256'] ?: '—' }}
                </div>
                @if ($row['image_url'])
                    <img src="{{ $row['image_url'] }}" alt="Step 20M candidate post {{ $row['post_id'] }}">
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
    </main>
</body>
</html>
