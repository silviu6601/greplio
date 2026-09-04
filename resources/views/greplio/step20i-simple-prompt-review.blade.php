<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20I — Simple Prompt Experiment Review</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f3f4f6; margin: 0; color: #111827; }
        header { background: #111827; color: #fff; padding: 18px 24px; }
        header h1 { margin: 0 0 4px; font-size: 18px; }
        header p { margin: 0; color: #d1d5db; font-size: 13px; }
        main { padding: 20px; max-width: 1240px; margin: 0 auto; }
        section.card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 20px; margin-bottom: 24px; }
        h2 { margin: 0 0 4px; font-size: 18px; color: #1d4ed8; }
        .sub { color: #4b5563; font-size: 13px; margin: 0 0 12px; }
        .block { margin: 12px 0; }
        .label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #6b7280; margin-bottom: 4px; }
        .copy, pre.prompt { white-space: pre-wrap; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; font-size: 13px; margin: 0; }
        pre.prompt { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        img { max-width: 100%; max-height: 700px; display: block; margin: 10px 0 0; border: 1px solid #d1d5db; border-radius: 8px; }
        .facts { font-size: 12px; margin-top: 8px; color: #374151; }
        .facts b { color: #111827; }
        .checks { margin-top: 14px; padding: 12px; border: 1px dashed #9ca3af; border-radius: 8px; background: #fffbeb; font-size: 12px; line-height: 1.7; }
    </style>
</head>
<body>
    <header>
        <h1>STEP 20I — SIMPLE PROMPT IMAGE EXPERIMENT V1</h1>
        <p>POST + QUALITY + RELEVANCE + NON-SPECIFIC-BUSINESS · raw gpt-image-2 review candidates · human review authoritative · nothing published</p>
    </header>
    <main>
        @foreach ($rows as $row)
            <section class="card">
                <h2>{{ $row['location_name'] }} — post {{ $row['post_id'] }}</h2>
                <p class="sub">STEP20I_SIMPLE_V1 · {{ $row['generated_at'] ?: 'not yet generated' }}</p>
                <div class="block">
                    <div class="label">Google Post (exact customer-facing text)</div>
                    <div class="copy">{{ $row['post_text'] }}</div>
                </div>
                <div class="block">
                    <div class="label">Exact final gpt-image-2 prompt</div>
                    <pre class="prompt">{{ $row['exact_prompt'] ?: 'Run the Step 20I experiment to generate this prompt.' }}</pre>
                </div>
                <div class="facts">
                    <b>Base instruction words:</b> {{ $row['word_counts']['base_instruction_words'] ?? '—' }} ·
                    <b>Post words:</b> {{ $row['word_counts']['post_words'] ?? '—' }} ·
                    <b>Total prompt words:</b> {{ $row['word_counts']['total_prompt_words'] ?? '—' }} ·
                    <b>SHA256:</b> {{ $row['image_sha256'] ?: '—' }}
                </div>
                @if ($row['image_url'])
                    <img src="{{ $row['image_url'] }}" alt="Step 20I candidate post {{ $row['post_id'] }}">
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
    </main>
</body>
</html>
