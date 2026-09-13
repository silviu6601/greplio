<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 24A — At-a-Glance Executive Dashboard Review</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1240px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 24px; margin: 0 0 6px; }
        .lede { margin: 0 0 16px; color: #374151; font-size: 14px; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin-bottom: 22px; font-size: 13px; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #0f766e; color: #fff; }
        .body { padding: 16px 18px; font-size: 13px; color: #374151; }
        .compare { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 12px; }
        .imagebox { border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; padding: 10px; text-align: center; font-size: 12px; color: #6b7280; }
        .imagebox img { max-width: 100%; border: 1px solid #e5e7eb; border-radius: 6px; background: #fff; }
        .imagebox strong { display: block; margin-bottom: 6px; color: #111827; font-size: 13px; }
        ul { margin: 6px 0 0; padding-left: 18px; }
        a { color: #0f766e; }
        @media (max-width: 900px) { .compare { grid-template-columns: 1fr; } h1 { font-size: 20px; } }
    </style>
</head>
<body>
<main class="wrap">
    <h1>Step 24A — At-a-Glance Executive Dashboard V1</h1>
    <p class="lede">BEFORE vs AFTER of the customer dashboard. Human visual review is required; automated tests alone are not acceptance.</p>

    <div class="meta">
        <span><strong>Live tenant:</strong> 49d2c5a6-157a-406a-a547-84cc376fd2c8 (Tom Toe workspace #1)</span>
        <span><strong>Demo tenant:</strong> bb63457c-3e69-49b5-bc77-38ab1abe82cd</span>
        <span><strong>Single-location fixture:</strong> a1111111-2222-4333-8444-555555555555</span>
        <span><strong>Viewports:</strong> 1440×900 and 390×844</span>
        <span><strong>External writes:</strong> 0 · <strong>AI calls:</strong> 0</span>
    </div>

    <section class="card">
        <h2>LIVE dashboard — BEFORE vs AFTER (desktop 1440px)</h2>
        <div class="body">
            BEFORE mixed the manager briefing, “Since Greplio went live”, and a five-period analytics matrix (742 numeric tokens, 8 tables, 5 simultaneous periods). AFTER shows one status hero, four headline KPIs, one period selector and two charts.
            <div class="compare">
                <div class="imagebox"><strong>BEFORE</strong><img src="{{ $images['before_live_desktop'] }}" alt="Dashboard before Step 24A"></div>
                <div class="imagebox"><strong>AFTER</strong><img src="{{ $images['after_live_desktop'] }}" alt="Dashboard after Step 24A"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>AFTER — LIVE mobile 390px</h2>
        <div class="body">
            Status, single primary action, and all four headline KPIs are visible in the first mobile viewport; no horizontal overflow.
            <div class="compare">
                <div class="imagebox"><strong>BEFORE (390px)</strong><img src="{{ $images['before_live_mobile'] }}" alt="Mobile dashboard before Step 24A"></div>
                <div class="imagebox"><strong>AFTER (390px)</strong><img src="{{ $images['after_live_mobile'] }}" alt="Mobile dashboard after Step 24A"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>AFTER — DEMO tenant (same dashboard, SAMPLE state)</h2>
        <div class="body">
            The sales demo uses the same executive cockpit; the SAMPLE banner stays visible and external writes remain blocked.
            <div class="compare">
                <div class="imagebox"><strong>Demo desktop</strong><img src="{{ $images['after_demo_desktop'] }}" alt="Demo dashboard desktop after Step 24A"></div>
                <div class="imagebox"><strong>Demo mobile 390px</strong><img src="{{ $images['after_demo_mobile'] }}" alt="Demo dashboard mobile after Step 24A"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>AFTER — SINGLE-LOCATION fixture (no portfolio jargon)</h2>
        <div class="body">
            One real location: the dashboard shows business-native signals (“Signals to look at”, last Google sync) with no “1 / 1 locations monitored”, no HQ comparison wording and no plural “locations needing attention”.
            <div class="compare">
                <div class="imagebox"><strong>Single location desktop</strong><img src="{{ $images['after_single_desktop'] }}" alt="Single location dashboard desktop"></div>
                <div class="imagebox"><strong>Single location mobile 390px</strong><img src="{{ $images['after_single_mobile'] }}" alt="Single location dashboard mobile"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Full LIVE page AFTER + contact sheet</h2>
        <div class="body">
            <ul>
                <li>Headline KPIs: 4 · Primary charts: 2 · Primary CTAs: 1</li>
                <li>Large analytics matrices on home: 0 (moved to Overview)</li>
                <li>Console errors: 0 · 5xx: 0 · Horizontal overflow: 0</li>
            </ul>
            <div class="compare">
                <div class="imagebox"><strong>Full page (desktop)</strong><img src="{{ $images['after_live_desktop_full'] }}" alt="Full dashboard page after Step 24A"></div>
                <div class="imagebox"><strong>Contact sheet</strong><img src="{{ $images['contact_sheet'] }}" alt="Step 24A dashboard contact sheet"></div>
            </div>
        </div>
    </section>
</main>
</body>
</html>
