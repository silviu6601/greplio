<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 24A.1 — Executive Dashboard Final Visual Clarity + Navigation</title>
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
        @media (max-width: 900px) { .compare { grid-template-columns: 1fr; } h1 { font-size: 20px; } }
    </style>
</head>
<body>
<main class="wrap">
    <h1>Step 24A.1 — Executive Dashboard Final Visual Clarity + Navigation</h1>
    <p class="lede">Focused corrections on top of the approved Step 24A architecture. Human visual review is required; automated tests alone are not acceptance.</p>

    <div class="meta">
        <span><strong>Live:</strong> 49d2c5a6-157a-406a-a547-84cc376fd2c8</span>
        <span><strong>Demo:</strong> bb63457c-3e69-49b5-bc77-38ab1abe82cd</span>
        <span><strong>Single location:</strong> a1111111-2222-4333-8444-555555555555</span>
        <span><strong>Charts:</strong> 190px desktop / 155px mobile</span>
        <span><strong>Nav badges:</strong> 0</span>
    </div>

    <section class="card">
        <h2>LIVE dashboard — compact charts, one attention language (1440×900)</h2>
        <div class="body">
            Chart canvases are 190px tall (was the dominant panel). The duplicated “Greplio did:” line above the KPIs is gone; the value block below is authoritative. The rating KPI and the rating-trend end point now come from the same canonical owner-rating series.
            <div class="compare">
                <div class="imagebox"><strong>LIVE desktop (first viewport)</strong><img src="{{ $images['live_desktop_top'] }}" alt="Live dashboard desktop"></div>
                <div class="imagebox"><strong>LIVE desktop (full page)</strong><img src="{{ $images['live_desktop_full'] }}" alt="Live dashboard full page"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>LIVE mobile 390×844</h2>
        <div class="body">
            Status, one primary action and all four KPIs remain in the first mobile viewport; charts stay compact and secondary.
            <div class="compare">
                <div class="imagebox"><strong>Mobile first viewport</strong><img src="{{ $images['live_mobile_top'] }}" alt="Live dashboard mobile"></div>
                <div class="imagebox"><strong>Mobile full page</strong><img src="{{ $images['live_mobile_full'] }}" alt="Live dashboard mobile full page"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Navigation — consolidated customer sidebar</h2>
        <div class="body">
            Before: 40 visible items in 12 groups with six competing attention badges (Alerts 471, Reviews 107, Reportable 15, Risk 81, Staff Tasks 326, Notifications 2,619). After: 11 visible destinations in Reputation / Growth / Reports / Portfolio, with specialist surfaces behind collapsed More / Team Management / Settings / Billing / Documentation groups and zero badges. Single-location workspaces see 9 destinations and no Portfolio group.
            <div class="compare">
                <div class="imagebox"><strong>Desktop sidebar</strong><img src="{{ $images['navigation_desktop'] }}" alt="Navigation desktop"></div>
                <div class="imagebox"><strong>Mobile sidebar</strong><img src="{{ $images['navigation_mobile'] }}" alt="Navigation mobile"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Demo + single-location adaptation</h2>
        <div class="body">
            The sales demo uses the same cockpit (SAMPLE banner retained) and the same simplified navigation. Single-location workspaces hide portfolio surfaces.
            <div class="compare">
                <div class="imagebox"><strong>Demo desktop</strong><img src="{{ $images['demo_desktop_top'] }}" alt="Demo dashboard"></div>
                <div class="imagebox"><strong>Single location desktop</strong><img src="{{ $images['single_desktop_top'] }}" alt="Single location dashboard"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Contact sheet</h2>
        <div class="body">
            <ul>
                <li>Headline KPIs: 4 · Primary charts: 2 (190px) · Primary CTAs: 1</li>
                <li>Large analytics matrices on home: 0 · Sidebar badges: 0</li>
                <li>Console errors: 0 · 5xx: 0 · Horizontal overflow: 0</li>
            </ul>
            <div class="imagebox"><strong>Step 24A.1 contact sheet</strong><img src="{{ $images['contact_sheet'] }}" alt="Step 24A.1 contact sheet"></div>
        </div>
    </section>
</main>
</body>
</html>
