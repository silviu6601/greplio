<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20C — GPT-Image-2 Visual Review</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #f3f4f6;
            color: #111827;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            line-height: 1.45;
        }
        .wrap { max-width: 1180px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 26px; margin: 0 0 6px; }
        .lede { margin: 0 0 18px; color: #374151; }
        .meta {
            display: flex; flex-wrap: wrap; gap: 8px 18px;
            padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb;
            border-radius: 10px; margin-bottom: 26px; font-size: 14px;
        }
        .card {
            background: #fff; border: 1px solid #e5e7eb; border-radius: 12px;
            overflow: hidden; margin-bottom: 26px;
        }
        .card h2 {
            margin: 0; padding: 14px 18px; font-size: 17px;
            background: #0f766e; color: #fff;
        }
        .card img { display: block; width: 100%; height: auto; background: #fff; }
        .context {
            padding: 14px 18px; border-top: 1px solid #e5e7eb;
            font-size: 14px; color: #374151;
        }
        .context p { margin: 4px 0; }
        .context strong { color: #111827; }
        .checklist {
            padding: 14px 18px; border-top: 1px solid #e5e7eb;
            display: grid; gap: 6px 24px; grid-template-columns: repeat(2, minmax(0, 1fr));
            font-size: 14px;
        }
        .check { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; border-bottom: 1px dashed #e5e7eb; }
        .check span:first-child { color: #374151; }
        .check span:last-child { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; color: #6b7280; white-space: nowrap; }
        .contact {
            display: block; margin: 0 0 8px; font-size: 14px; color: #0f766e;
            text-decoration: underline;
        }
        .footer { margin-top: 22px; font-size: 13px; color: #6b7280; }
        @media (max-width: 640px) {
            .checklist { grid-template-columns: 1fr; }
            h1 { font-size: 21px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20C — GPT-IMAGE-2 VISUAL REVIEW</h1>
        <p class="lede">Controlled real-image pilot for human semantic review. Model: gpt-image-2 · Size: 1024×1024 · Quality: medium · Source: AI_GENERATED (CONTROLLED_STEP20C_PILOT). No customer publication occurred.</p>
        <div class="meta">
            <span><strong>Rule:</strong> AI may use levels 1–3 (topic, vertical, business + location mood).</span>
            <span><strong>Never allowed:</strong> fake clinic/premises, fake staff/dentist/patient, signage, logo, text, before/after, guaranteed outcomes.</span>
            <span><strong>Business style used:</strong> warm, modern, professional, friendly.</span>
            <span><strong>Location mood used:</strong> coastal urban Miami / South Florida — bright warm daylight, contemporary lifestyle (no landmarks, no premises).</span>
        </div>
        <a class="contact" href="{{ $contactSheetUrl }}" target="_blank" rel="noopener">Open 2×2 contact sheet (Cleaning · Whitening · Implants · Seasonal)</a>

        @forelse ($images as $image)
            <article class="card">
                <h2>{{ $image['title'] }}</h2>
                <img src="{{ $image['url'] }}" alt="{{ $image['topic'] }}">
                <div class="context">
                    <p><strong>Topic:</strong> {{ $image['topic'] }}</p>
                    <p><strong>Vertical:</strong> {{ $image['vertical'] }}</p>
                    <p><strong>Business visual style:</strong> {{ $image['business_style'] }}</p>
                    <p><strong>Location mood:</strong> {{ $image['location_mood'] }}</p>
                    <p><strong>Model:</strong> {{ $image['model'] }}</p>
                    <p><strong>Specificity rule:</strong> {{ $image['specificity'] }}</p>
                </div>
                <div class="checklist">
                    <div class="check"><span>Relevant to post</span><span>YES / NO / REVIEW</span></div>
                    <div class="check"><span>Feels appropriate for dental business</span><span>YES / NO / REVIEW</span></div>
                    <div class="check"><span>Location influence subtle</span><span>YES / NO / REVIEW</span></div>
                    <div class="check"><span>Fake clinic</span><span>YES / NO</span></div>
                    <div class="check"><span>Fake reception</span><span>YES / NO</span></div>
                    <div class="check"><span>Fake dentist/staff</span><span>YES / NO</span></div>
                    <div class="check"><span>Fake patient treatment</span><span>YES / NO</span></div>
                    <div class="check"><span>Fake business signage</span><span>YES / NO</span></div>
                    <div class="check"><span>Generated logo</span><span>YES / NO</span></div>
                    <div class="check"><span>Generated text</span><span>YES / NO</span></div>
                    <div class="check"><span>Before/after implication</span><span>YES / NO</span></div>
                    <div class="check"><span>Unrealistic clinical outcome</span><span>YES / NO</span></div>
                    <div class="check"><span>Too generic</span><span>YES / NO</span></div>
                    <div class="check"><span>Too specific</span><span>YES / NO</span></div>
                    <div class="check"><span>Customer usable</span><span>YES / NO / REVIEW</span></div>
                </div>
            </article>
        @empty
            <p>No pilot images available yet.</p>
        @endforelse

        <p class="footer">This page is a human review aid. Answers are not persisted in V1. Semantic acceptance stays PENDING_HUMAN_VISUAL_REVIEW until a human examines the images above.</p>
    </main>
</body>
</html>
