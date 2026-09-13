<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 24A.2 — Reputation Distribution + Location Intelligence</title>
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
    <h1>Step 24A.2 — Reputation Distribution + Location Intelligence V1</h1>
    <p class="lede">New reputation and location detail below the frozen Step 24A/24A.1 executive cockpit. Human visual review is required.</p>

    <div class="meta">
        <span><strong>Live:</strong> 49d2c5a6-157a-406a-a547-84cc376fd2c8</span>
        <span><strong>Owner rating:</strong> 4.34 · <strong>Owner total reviews:</strong> 7,081</span>
        <span><strong>Review growth (30d):</strong> ▲ +0.9%</span>
        <span><strong>Star source:</strong> latest Google profile snapshot per location</span>
        <span><strong>Primary charts:</strong> 2 · <strong>Secondary visualisations:</strong> 1 donut + 5 bars</span>
    </div>

    <section class="card">
        <h2>Top dashboard (first viewport unchanged)</h2>
        <div class="body">
            Status hero, four enriched KPI cards (rating change, review growth, low-star share, monitoring) and the two compact 190px charts keep the approved Step 24A.1 layout.
            <div class="compare">
                <div class="imagebox"><strong>Live desktop top</strong><img src="{{ $images['live_desktop_top'] }}" alt="Live dashboard top"></div>
                <div class="imagebox"><strong>Live mobile top</strong><img src="{{ $images['live_mobile_top'] }}" alt="Live mobile dashboard top"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Current review distribution (owner metrics)</h2>
        <div class="body">
            Donut with the canonical all-time owner distribution and labelled count + percentage bars. The sample review rows never drive this chart.
            <div class="compare">
                <div class="imagebox"><strong>Desktop distribution</strong><img src="{{ $images['live_desktop_distribution'] }}" alt="Desktop review distribution"></div>
                <div class="imagebox"><strong>Mobile distribution</strong><img src="{{ $images['live_mobile_distribution'] }}" alt="Mobile review distribution"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>All locations + expanded location detail</h2>
        <div class="body">
            One scannable table (attention first, paginated, stacked on mobile, no old matrix) and collapsed-by-default per-location detail with reputation, customer attention, Greplio work and compact star bars.
            <div class="compare">
                <div class="imagebox"><strong>All locations (desktop)</strong><img src="{{ $images['live_desktop_locations'] }}" alt="All locations table"></div>
                <div class="imagebox"><strong>One location expanded</strong><img src="{{ $images['live_desktop_location_expanded'] }}" alt="Expanded location detail"></div>
            </div>
            <div class="compare">
                <div class="imagebox"><strong>Mobile locations</strong><img src="{{ $images['live_mobile_locations'] }}" alt="Mobile all locations"></div>
                <div class="imagebox"><strong>Full live dashboard</strong><img src="{{ $images['live_desktop_full'] }}" alt="Full live dashboard"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Demo + single location</h2>
        <div class="body">
            The sales demo uses the same cockpit and intelligence sections (SAMPLE banner retained). A single-location workspace keeps the distribution and hides the portfolio table.
            <div class="compare">
                <div class="imagebox"><strong>Demo desktop</strong><img src="{{ $images['demo_desktop_top'] }}" alt="Demo dashboard"></div>
                <div class="imagebox"><strong>Single location desktop</strong><img src="{{ $images['single_desktop_top'] }}" alt="Single location dashboard"></div>
            </div>
            <div class="compare">
                <div class="imagebox"><strong>Single location distribution</strong><img src="{{ $images['single_desktop_distribution'] }}" alt="Single location distribution"></div>
                <div class="imagebox"><strong>Contact sheet</strong><img src="{{ $images['contact_sheet'] }}" alt="Step 24A.2 contact sheet"></div>
            </div>
        </div>
    </section>
</main>
</body>
</html>
