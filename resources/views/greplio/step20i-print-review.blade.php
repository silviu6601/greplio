<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20I Simple Prompt Human Review PDF</title>
    <style>
        @page { size: A4; margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #111827; }
        .page { page-break-after: always; height: 274mm; overflow: hidden; }
        .page:last-child { page-break-after: auto; }
        h1 { font-size: 15px; margin: 0 0 3px; }
        h2 { font-size: 13px; margin: 0 0 6px; color: #1d4ed8; }
        .sub { color: #4b5563; font-size: 9px; margin-bottom: 6px; }
        .label { font-size: 8px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin: 6px 0 2px; }
        .copy, pre.prompt { white-space: pre-wrap; background: #f3f4f6; border: 1px solid #e5e7eb; border-radius: 6px; padding: 5px 8px; font-size: 8.5px; margin: 0; }
        pre.prompt { line-height: 1.35; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        img { max-width: 100%; max-height: 250px; display: block; margin: 6px auto 0; border: 1px solid #d1d5db; border-radius: 6px; }
        .facts { font-size: 8px; margin-top: 5px; color: #374151; }
        .checks { margin-top: 7px; padding: 5px 8px; border: 1px dashed #9ca3af; border-radius: 6px; font-size: 7.5px; line-height: 1.5; }
        .checks b { font-size: 8.5px; }
    </style>
</head>
<body>
    @foreach ($rows as $row)
        <section class="page">
            <h1>STEP 20I — SIMPLE PROMPT EXPERIMENT · HUMAN REVIEW</h1>
            <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
            <p class="sub">STEP20I_SIMPLE_V1 · generated {{ $row['generated_at'] ?: '—' }} · SHA256 {{ $row['image_sha256'] ?: '—' }}</p>
            <div class="label">Google Post — full exact text</div>
            <div class="copy">{{ $row['post_text'] }}</div>
            <div class="label">Exact image prompt</div>
            <pre class="prompt">{{ $row['exact_prompt'] }}</pre>
            <div class="facts">
                Base instruction words {{ $row['word_counts']['base_instruction_words'] ?? '—' }} ·
                Post words {{ $row['word_counts']['post_words'] ?? '—' }} ·
                Total prompt words {{ $row['word_counts']['total_prompt_words'] ?? '—' }} ·
                Model gpt-image-2 · quality high · 1024x1024
            </div>
            @if ($row['image_url'])
                <img src="{{ $row['image_url'] }}" alt="Step 20I raw candidate post {{ $row['post_id'] }}">
            @endif
            <div class="checks">
                <b>HUMAN REVIEW (do not auto-fill):</b><br>
                HIGH QUALITY PHOTO: YES / NO / REVIEW<br>
                CLEARLY RELEVANT TO POST: YES / NO / REVIEW<br>
                NATURAL PHOTOGRAPH: YES / NO / REVIEW<br>
                TOO GENERIC: YES / NO / REVIEW<br>
                TOO SPECIFIC TO BUSINESS: YES / NO / REVIEW<br>
                COULD BE MISTAKEN FOR ACTUAL BUSINESS: YES / NO / REVIEW<br>
                STOCK PHOTO FEEL: YES / NO / REVIEW<br>
                FAKE PREMISES: YES / NO<br>
                FAKE STAFF/CUSTOMER: YES / NO<br>
                FAKE PRODUCT/MENU ITEM: YES / NO<br>
                LOGO/SIGNAGE/TEXT: YES / NO<br>
                WOULD YOU PUBLISH IT: YES / NO / REVIEW
            </div>
        </section>
    @endforeach
</body>
</html>
