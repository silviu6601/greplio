<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 20C — Real Multi-Location Post Pilot</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1080px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 25px; margin: 0 0 6px; }
        .lede { margin: 0 0 16px; color: #374151; font-size: 14px; }
        .notice {
            background: #fffbeb; border: 1px solid #fde68a; color: #78350f;
            border-radius: 10px; padding: 12px 14px; margin-bottom: 20px; font-size: 14px;
        }
        .meta {
            display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px;
            background: #fff; border: 1px solid #e5e7eb; border-radius: 10px;
            margin-bottom: 22px; font-size: 13px;
        }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #1d4ed8; color: #fff; }
        .grid { padding: 16px 18px; display: grid; gap: 10px 28px; grid-template-columns: repeat(2, minmax(0, 1fr)); font-size: 13px; }
        .grid .full { grid-column: 1 / -1; }
        .grid .label { color: #6b7280; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 2px; }
        .copybox { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 12px 14px; white-space: pre-wrap; font-size: 14px; }
        .imagebox {
            display: flex; align-items: center; justify-content: center; min-height: 190px;
            border: 1px dashed #d1d5db; border-radius: 8px; color: #6b7280;
            font-size: 13px; background: #f9fafb; padding: 12px;
        }
        .imagebox img { max-width: 100%; max-height: 420px; }
        .status { font-weight: 600; }
        .status.ok { color: #047857; }
        .status.warn { color: #b45309; }
        .status.bad { color: #b91c1c; }
        a.contact { color: #1d4ed8; text-decoration: underline; font-size: 14px; }
        .footer { margin-top: 18px; font-size: 13px; color: #6b7280; }
        @media (max-width: 760px) {
            .grid { grid-template-columns: 1fr; }
            h1 { font-size: 21px; }
        }
    </style>
</head>
<body>
    <main class="wrap">
        <h1>STEP 20C — REAL MULTI-LOCATION POST PILOT</h1>
        <p class="lede">Internal review aid for user tomtoe6600@gmail.com. All posts are DRAFT / PENDING APPROVAL. Nothing was published to Google.</p>
        @if ($allHaveImages)
            <div class="meta" style="background:#ecfdf5;border-color:#a7f3d0;">
                <span><strong>Image status:</strong> all 5 pilot posts have AI images (gpt-image-2, quality high, 1024×1024) generated through the canonical Content Manager image pipeline.</span>
            </div>
        @else
            <div class="notice">
                <strong>Image status:</strong> no approved real media was relevant and some/all GPT-Image-2 generations are still pending or blocked;
                those drafts remain valid with NO_IMAGE for human review.
            </div>
        @endif
        <div class="meta">
            <span><strong>Status:</strong> DRAFT / PENDING APPROVAL</span>
            <span><strong>Text model:</strong> DeepSeek (deepseek-v4-flash)</span>
            <span><strong>Image model (intended):</strong> gpt-image-2 · high · 1024×1024</span>
            <span><strong>Marker:</strong> STEP20C_REAL_MULTILOCATION_PILOT_20260903</span>
        </div>
        <a class="contact" href="{{ $contactSheetUrl }}" target="_blank" rel="noopener">Open deterministic contact sheet</a>

        @forelse ($rows as $row)
            <article class="card">
                <h2>{{ $row['location_name'] }} — {{ $row['vertical'] }}</h2>
                <div class="grid">
                    <div class="full"><div class="label">Post text</div><div class="copybox">{{ $row['copy'] }}</div></div>
                    <div><div class="label">Topic</div>{{ $row['topic'] }}</div>
                    <div><div class="label">Scheduled for (UTC)</div>{{ $row['scheduled_for'] }}</div>
                    <div><div class="label">Status</div><span class="status ok">{{ $row['status'] }}</span></div>
                    <div><div class="label">Image source</div>{{ $row['image_source'] }}</div>
                    <div><div class="label">Image model / quality</div>{{ $row['image_model'] }} / {{ $row['image_quality'] }}</div>
                    <div><div class="label">Visual archetype</div>{{ $row['image_archetype'] }}</div>
                    <div><div class="label">Publish now</div>
                        @if ($row['can_publish_now'])
                            <span class="status ok">YES</span>
                        @else
                            <span class="status warn">NO</span> ({{ $row['publish_blocker'] ?? 'unknown' }})
                        @endif
                    </div>
                    <div class="full">
                        <div class="label">Image</div>
                        @if ($row['image_url'] !== null)
                            <div class="imagebox"><img src="{{ $row['image_url'] }}" alt="{{ $row['location_name'] }} pilot image"></div>
                        @else
                            <div class="imagebox">NO_IMAGE — AI generation blocked by provider credit; post remains valid for human review.</div>
                        @endif
                    </div>
                </div>
            </article>
        @empty
            <p>No pilot posts found.</p>
        @endforelse

        <p class="footer">Human review aid only. Semantic acceptance stays READY_FOR_HUMAN_REVIEW until the pilot drafts and any retried images are inspected.</p>
    </main>
</body>
</html>
