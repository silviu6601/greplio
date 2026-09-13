<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Step 24A.2.1 — Dashboard Metric Semantic Reconciliation</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f3f4f6; color: #111827; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; line-height: 1.45; }
        .wrap { max-width: 1240px; margin: 0 auto; padding: 28px 16px 64px; }
        h1 { font-size: 24px; margin: 0 0 6px; }
        .lede { margin: 0 0 16px; color: #374151; font-size: 14px; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 12px 14px; background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; margin-bottom: 22px; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e5e7eb; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden; margin-bottom: 22px; }
        .card h2 { margin: 0; padding: 13px 18px; font-size: 16px; background: #0f766e; color: #fff; }
        .body { padding: 16px 18px; font-size: 13px; color: #374151; }
        .compare { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 12px; }
        .imagebox { border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; padding: 10px; text-align: center; font-size: 12px; color: #6b7280; }
        .imagebox img { max-width: 100%; border: 1px solid #e5e7eb; border-radius: 6px; background: #fff; }
        .imagebox strong { display: block; margin-bottom: 6px; color: #111827; font-size: 13px; }
        @media (max-width: 900px) { .compare { grid-template-columns: 1fr; } h1 { font-size: 20px; } }
    </style>
</head>
<body>
<main class="wrap">
    <h1>Step 24A.2.1 — Dashboard Metric Semantic Reconciliation</h1>
    <p class="lede">Semantic correction only: the approved Step 24A.2 visual design is unchanged. Human visual review required.</p>

    <div class="meta">
        <span><strong>Root cause:</strong> the KPI read "rating ≤ 2 OR is_risky"; the distribution/table read strict 1★+2★</span>
        <span><strong>Fix:</strong> one canonical period low-star metric (strict 1★+2★, same scope/boundary)</span>
        <span><strong>Growth:</strong> owner-total delta, not the observed row count</span>
        <span><strong>Live 30d:</strong> 18 low-star / 76 observed / 24% · owner +63 / +0.9%</span>
    </div>

    <section class="card">
        <h2>Live values (30 / 7 / 90 day) — every surface reconciles</h2>
        <div class="body">
            <table>
                <thead><tr><th>Period</th><th>KPI low-star</th><th>Table Σ low-star</th><th>Observed reviews</th><th>KPI share</th><th>Distribution share</th><th>Owner growth</th></tr></thead>
                <tbody>
                    <tr><td>30 days</td><td>18</td><td>18</td><td>76</td><td>24%</td><td>24%</td><td>+63 (+0.9%)</td></tr>
                    <tr><td>7 days</td><td>4</td><td>4</td><td>20</td><td>20%</td><td>20%</td><td>+19 (+0.3%)</td></tr>
                    <tr><td>90 days</td><td>67</td><td>67</td><td>256</td><td>26%</td><td>26%</td><td>— no earlier total</td></tr>
                </tbody>
            </table>
            <p style="margin-top:10px">
                The two rows that caused the reported 20 vs 18 were review ids 296 and 358 (RoofTop at Exchange Place, 5★,
                <code>is_risky = true</code>). Strict 1★+2★ observed reviews = 18; rating ≤ 2 OR risky = 20. The headline
                now uses the strict metric and the risk signal stays on the Dashboard hero needs-you evidence.
            </p>
        </div>
    </section>

    <section class="card">
        <h2>Top dashboard (frozen) + distribution</h2>
        <div class="body">
            <div class="compare">
                <div class="imagebox"><strong>Live desktop top</strong><img src="{{ $images['live_desktop_top'] }}" alt="Live dashboard top"></div>
                <div class="imagebox"><strong>Live distribution</strong><img src="{{ $images['live_desktop_distribution'] }}" alt="Live review distribution"></div>
            </div>
            <div class="compare">
                <div class="imagebox"><strong>Mobile top</strong><img src="{{ $images['live_mobile_top'] }}" alt="Mobile dashboard top"></div>
                <div class="imagebox"><strong>Mobile distribution</strong><img src="{{ $images['live_mobile_distribution'] }}" alt="Mobile distribution"></div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>All Locations + collapsed location detail</h2>
        <div class="body">
            Column labels now distinguish sources: <em>Reviews observed</em> (synced activity) and <em>Total review growth</em>
            (owner totals). The accordion header no longer repeats rating/review counts from the table.
            <div class="compare">
                <div class="imagebox"><strong>Live all locations</strong><img src="{{ $images['live_desktop_locations'] }}" alt="All locations"></div>
                <div class="imagebox"><strong>Location details (one expanded)</strong><img src="{{ $images['live_desktop_location_details'] }}" alt="Location details"></div>
            </div>
            <div class="compare">
                <div class="imagebox"><strong>Mobile all locations</strong><img src="{{ $images['live_mobile_locations'] }}" alt="Mobile all locations"></div>
                <div class="imagebox"><strong>Contact sheet</strong><img src="{{ $images['contact_sheet'] }}" alt="Contact sheet"></div>
            </div>
        </div>
    </section>
</main>
</body>
</html>
