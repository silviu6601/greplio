<?php

/**
 * Recurring growth intelligence. Prioritization and freshness rules are versioned here;
 * change the version with any rule change so stored opportunities say which rules made them.
 */
return [
    'version' => 'ci-1.3',

    // Days before each kind of evidence counts as stale. Stale evidence is reported, not bought.
    'freshness_days' => ['competitor' => 30, 'discovery' => 30,
        'demand' => (int) env('CI_FRESH_DEMAND_DAYS', 90),
        'ranking' => (int) env('CI_FRESH_RANKING_DAYS', 30),
        'profile' => (int) env('CI_FRESH_PROFILE_DAYS', 30),
    ],

    // Paid collection needs this switch AND no spending pause. A schedule alone never spends.
    'ai_enabled' => (bool) env('INTELLIGENCE_AI', true),
    'knowledge_modules' => ['action_planning', 'business_growth', 'business_manager', 'category_intelligence', 'competitor_intelligence', 'local_ranking', 'local_search', 'product_intelligence', 'service_intelligence'],
    'qa' => [
        'location_ids' => env('QA_INTELLIGENCE_LOCATIONS'),
        'cron' => env('QA_INTELLIGENCE_CRON'),
        'simulated' => (bool) env('QA_INTELLIGENCE_SIMULATED', false),
    ],
    'paid_refresh_enabled' => (bool) env('CI_PAID_REFRESH_ENABLED', false),
    'monthly_cap_per_location_usd' => (float) env('CI_MONTHLY_CAP_PER_LOCATION_USD', 0.50),
    // Recurring Maps scans submit and release immediately; the scheduled recovery command
    // completes the paid reads so a provider queue never holds the collection worker.
    'async_maps_wait_seconds' => (int) env('CI_ASYNC_MAPS_WAIT_SECONDS', 0),

    // Measured on DEV from the purchase ledger (queued Maps point, keyword volume batch, listing).
    'unit_usd' => ['posts' => 0.00225, 'map_point' => 0.0006, 'volume_batch' => 0.09, 'listing' => 0.0054, 'reviews' => 0.0015],

    'rules' => [
        'strength_top3_share' => 0.5,
        'trend_change' => 0.25,
        'trend_minimum_volume' => 50,
        'season_uplift' => 1.25,
        'trust_review_ratio' => 2.0,
        'trust_review_minimum' => 25,
        'next_actions' => 3,
        // Monthly searches below which a newly found search is not worth a map measurement.
        'map_minimum_volume' => 20,
    ],

    'limits' => ['new_measurements' => 2, 'tracked_new' => 6, 'discovered' => 40, 'discovered_shown' => 8, 'competitors' => 3, 'advice' => 12, 'category' => 2, 'visibility' => 5, 'confirm' => 6, 'profile' => 3, 'trend' => 2, 'seasonal' => 2],
];
