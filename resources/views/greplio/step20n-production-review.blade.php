<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20N — Real M.3 Production Posts Review</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        header { background: #111827; color: #fff; padding: 18px 24px; }
        header h1 { margin: 0 0 4px; font-size: 18px; }
        header p { margin: 0; color: #d1d5db; font-size: 13px; }
        main { padding: 20px; max-width: 1240px; margin: 0 auto; }
        section.card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 20px; margin-bottom: 24px; }
        h2 { margin: 0 0 4px; font-size: 18px; color: #15803d; }
        .sub { color: #4b5563; font-size: 13px; margin: 0 0 12px; }
        .block { margin: 12px 0; }
        .label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 4px; }
        .copy, pre.prompt { white-space: pre-wrap; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; font-size: 14px; margin: 0; line-height: 1.5; }
        .pill { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 10px 12px; font-size: 15px; font-weight: 600; }
        pre.prompt { font-size: 12px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        img { max-width: 100%; display: block; margin: 10px 0 0; border: 1px solid #d1d5db; border-radius: 8px; }
        .facts { font-size: 12px; margin-top: 8px; color: #374151; }
        .facts b { color: #111827; }
        .checks { margin-top: 14px; padding: 12px; border: 1px dashed #9ca3af; border-radius: 8px; background: #fffbeb; font-size: 12px; line-height: 1.7; }
    </style>
</head>
<body>
    <header>
        <h1>STEP 20N — REAL MULTI-LOCATION M.3 PRODUCTION RUN</h1>
        <p>Five new real Google Post drafts · canonical Step20M.3 theme-first images · DRAFT / PENDING APPROVAL · nothing published</p>
    </header>
    <main>
        @foreach ($rows as $row)
            <section class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
                <p class="sub">{{ $row['publish_status'] }} · scheduled {{ $row['scheduled_for'] ?: '—' }} · {{ $row['language_code'] }} · {{ $row['business_category'] }}</p>
                <div class="block">
                    <div class="label">Topic</div>
                    <div class="copy">{{ $row['topic'] }}</div>
                </div>
                <div class="block">
                    <div class="label">Google Post copy (full exact text)</div>
                    <div class="copy">{{ $row['post_text'] }}</div>
                </div>
                @if ($row['previous_copy'])
                    <div class="block">
                        <div class="label">Previous copy (corrected — dynamic metrics removed)</div>
                        <div class="copy">{{ $row['previous_copy'] }}</div>
                    </div>
                @endif
                <div class="block">
                    <div class="label">CATEGORY_CONTEXT (secondary)</div>
                    <div class="pill">{{ $row['category_context'] ?: '—' }}</div>
                </div>
                <div class="block">
                    <div class="label">PRIMARY_POST_THEME (main subject/action)</div>
                    <div class="pill">{{ $row['primary_post_theme'] ?: '—' }}</div>
                </div>
                <div class="block">
                    <div class="label">Exact image prompt</div>
                    <pre class="prompt">{{ $row['exact_prompt'] ?: '—' }}</pre>
                </div>
                <div class="facts">
                    <b>Strategy:</b> {{ $row['image_strategy'] }} ·
                    <b>Source:</b> {{ $row['image_source'] ?: '—' }} ·
                    <b>Model:</b> {{ $row['image_model'] }} {{ $row['image_quality'] }} {{ $row['image_size'] }} ·
                    <b>Attempts:</b> {{ $row['image_attempts'] }} ·
                    <b>SHA256:</b> {{ $row['image_sha256'] ?: '—' }}
                </div>
                @if ($row['image_url'])
                    @if ($row['previous_image_url'])
                        <div class="label" style="margin-top:10px;">OLD IMAGE (human-regenerated — hard failure)</div>
                        <img src="{{ $row['previous_image_url'] }}" alt="Previous Step 20N image post {{ $row['post_id'] }}">
                        <div class="label" style="margin-top:10px;">CORRECTED IMAGE</div>
                    @endif
                    <img src="{{ $row['image_url'] }}" alt="Step 20N final image post {{ $row['post_id'] }}">
                @else
                    <div class="copy">NO IMAGE</div>
                @endif
            </section>
        @endforeach
    </main>
</body>
</html>
