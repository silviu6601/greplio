<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20C — Human-First GPT-Image-2 Visual Review</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1320px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 26px; margin: 0 0 6px; }
        .lede { margin: 0 0 18px; color: #374151; }
        .fail {
            background: #fef2f2; border: 1px solid #fecaca; color: #7f1d1d;
            border-radius: 10px; padding: 12px 14px; margin-bottom: 18px; font-size: 14px;
        }
        .meta {
            display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px;
            background: #fff; border: 1px solid #e5e7eb; border-radius: 10px;
            margin-bottom: 24px; font-size: 14px;
        }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 26px; }
        .card h2 { margin: 0; padding: 14px 18px; font-size: 17px; background: #0f766e; color: #fff; }
        .pair { display: grid; grid-template-columns: 1fr 1fr; gap: 0; border-top: 1px solid #e5e7eb; }
        .pair > div { padding: 14px 18px; }
        .pair > div + div { border-left: 1px solid #e5e7eb; }
        .pair figure { margin: 0; }
        .pair img { display: block; width: 100%; height: auto; background: #fff; }
        .tag { display: inline-block; font-size: 12px; font-weight: 600; padding: 3px 8px; border-radius: 999px; margin-bottom: 8px; }
        .tag.old { background: #fee2e2; color: #991b1b; }
        .tag.new { background: #dcfce7; color: #166534; }
        .context { padding: 12px 18px; border-top: 1px solid #e5e7eb; font-size: 14px; color: #374151; }
        .context p { margin: 4px 0; }
        .context strong { color: #111827; }
        .checklist { padding: 12px 18px; border-top: 1px solid #e5e7eb; display: grid; gap: 6px 24px; grid-template-columns: repeat(2, minmax(0, 1fr)); font-size: 14px; }
        .check { display: flex; justify-content: space-between; gap: 12px; padding: 4px 0; border-bottom: 1px dashed #e5e7eb; }
        .check span:first-child { color: #374151; }
        .check span:last-child { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; color: #6b7280; white-space: nowrap; }
        .contact { display: block; margin: 0 0 8px; font-size: 14px; color: #0f766e; text-decoration: underline; }
        .footer { margin-top: 22px; font-size: 13px; color: #6b7280; }
        @media (max-width: 760px) {
            .pair { grid-template-columns: 1fr; }
            .pair > div + div { border-left: 0; border-top: 1px solid #e5e7eb; }
            .checklist { grid-template-columns: 1fr; }
            h1 { font-size: 21px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20C — HUMAN-FIRST GPT-IMAGE-2 VISUAL REVIEW</h1>
        <p class="lede">Controlled correction pilot for human semantic review. Model: gpt-image-2 · Quality: high · Size: 1024×1024 · Source: AI_GENERATED (CONTROLLED_STEP20C_HUMAN_FIRST_PILOT). No customer publication occurred.</p>
        <div class="fail">
            <strong>PREVIOUS PILOT HUMAN REVIEW: FAIL</strong> — the earlier GPT-Image-2 pilot produced fabricated dental operatories/chairs/instruments (cleaning, whitening, seasonal) and a literal tooth/implant hardware model (implants). Those four images remain below as OLD FAILED evidence and were not deleted.
        </div>
        <div class="meta">
            <span><strong>New principle:</strong> benefit-first · human-first · lifestyle-first · editorial social-media imagery.</span>
            <span><strong>Dental default:</strong> generic smiling adults/families in everyday settings — never equipment, premises or procedure-first visuals.</span>
            <span><strong>Location:</strong> subtle abstract mood only (warm daylight, airy contemporary feel); no city names, landmarks or waterfront in normal service prompts.</span>
            <span><strong>People:</strong> generic lifestyle models, never presented as patients, dentists, staff or the owner; no uniforms or badges.</span>
            <span><strong>Quality:</strong> high.</span>
        </div>
        <a class="contact" href="{{ $contactSheetUrl }}" target="_blank" rel="noopener">Open comparison contact sheet (OLD FAILED row vs NEW HUMAN-FIRST row)</a>

        @forelse ($rows as $row)
            <article class="card">
                <h2>{{ $row['title'] }}</h2>
                <div class="pair">
                    <div>
                        <span class="tag old">OLD FAILED PILOT</span>
                        <figure><img src="{{ $row['old_url'] }}" alt="Previous failed pilot for {{ $row['title'] }}"></figure>
                    </div>
                    <div>
                        <span class="tag new">NEW HUMAN-FIRST PILOT</span>
                        <figure><img src="{{ $row['new_url'] }}" alt="{{ $row['topic'] }}"></figure>
                    </div>
                </div>
                <div class="context">
                    <p><strong>Topic:</strong> {{ $row['topic'] }}</p>
                    <p><strong>Visual archetype:</strong> {{ $row['archetype'] }}</p>
                    <p><strong>Concept:</strong> {{ $row['subject'] }}</p>
                    <p><strong>Location mood:</strong> {{ $row['location_mood'] }}</p>
                    <p><strong>Model / quality:</strong> {{ $row['model'] }}</p>
                    <p><strong>Rule:</strong> {{ $row['specificity'] }}</p>
                </div>
                <div class="checklist">
                    <div class="check"><span>Person / human present</span><span>YES / NO</span></div>
                    <div class="check"><span>Natural smile</span><span>YES / NO</span></div>
                    <div class="check"><span>Relevant to post</span><span>YES / NO / REVIEW</span></div>
                    <div class="check"><span>Social-media appropriate</span><span>YES / NO / REVIEW</span></div>
                    <div class="check"><span>Too clinical</span><span>YES / NO</span></div>
                    <div class="check"><span>Dental equipment</span><span>YES / NO</span></div>
                    <div class="check"><span>Fake premises</span><span>YES / NO</span></div>
                    <div class="check"><span>Tooth / implant model</span><span>YES / NO</span></div>
                    <div class="check"><span>Fake staff</span><span>YES / NO</span></div>
                    <div class="check"><span>Generated text</span><span>YES / NO</span></div>
                    <div class="check"><span>Location too literal</span><span>YES / NO</span></div>
                    <div class="check"><span>Too generic</span><span>YES / NO</span></div>
                    <div class="check"><span>Customer usable</span><span>YES / NO / REVIEW</span></div>
                </div>
            </article>
        @empty
            <p>No pilot images available yet.</p>
        @endforelse

        <p class="footer">Human review aid only; answers are not persisted in V1. Semantic acceptance stays PENDING_HUMAN_REVIEW until a human examines the NEW four images above.</p>
    </main>
</body>
</html>
