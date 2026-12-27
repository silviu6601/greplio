<?php

return [
    // Off in production until the owner approves the release.
    'enabled' => (bool) env('GROWTH_REPORT_ENABLED', false),
    'python' => env('GROWTH_REPORT_PYTHON', 'python3'),
    'node' => env('GROWTH_REPORT_NODE', 'node'),
    // Browser used to read the business's website, when not the one Playwright ships with.
    'chromium' => env('GROWTH_REPORT_CHROMIUM'),
    // Searches measured on the 10x10 map for one report.
    // The website reader runs as this unprivileged user, from a copy it can read. Without it a root
    // worker does not open business websites at all.
    'browser_user' => env('GROWTH_REPORT_BROWSER_USER'),
    'browser_dir' => env('GROWTH_REPORT_BROWSER_DIR'),

    'max_scans' => (int) env('GROWTH_REPORT_MAX_SCANS', 8),

    // Grid side length: every search is screened, and the ones whose places disagree are
    // looked at more closely. Odd sizes nest and include the exact centre.
    'grid' => [
        'screen' => (int) env('GROWTH_REPORT_GRID_SCREEN', 3),
        'detail' => (int) env('GROWTH_REPORT_GRID_DETAIL', 5),
        'max_detail' => (int) env('GROWTH_REPORT_GRID_MAX_DETAIL', 4),
        'mode' => env('GROWTH_REPORT_MAPS_MODE', 'standard'),
    ],
    'service_checks_per_day' => 100,
    'service_checks_per_day_total' => 1500,
    'service_checks_per_day_per_address' => 200,
];
