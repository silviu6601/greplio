<?php

return [
    'shared_test_budget' => env('GREPLIO_SHARED_TEST_BUDGET', true),

    /*
     * Trusted deployment tier. This is read only from the deployment's own
     * configuration (never from HTTP Host or forwarded headers), so a request
     * cannot select the relaxed development budget by sending a spoofed host.
     *
     * The dedicated DEV deployment sets GREPLIO_DEPLOYMENT_TIER=development.
     * Production leaves this unset and keeps its own budget policy.
     */
    'development_tier' => env('GREPLIO_DEPLOYMENT_TIER', 'production'),

    'registry_version' => env('PROFILE_AUDIT_REGISTRY_VERSION', '2026.12.02.1'),

    /*
     * Deterministic audit rule catalogue version.
     *
     * Changing this version invalidates any cached rule evaluation results and
     * forces AI interpretations of deterministic findings to be refreshed. The
     * catalogue is versioned separately from the capability registry because
     * threshold and wording changes can be reviewed without changing the
     * underlying capability matrix.
     */
    'rules_version' => env('PROFILE_AUDIT_RULES_VERSION', '2026.12.09.1'),

    'website' => [
        'enabled' => (bool) env('PROFILE_AUDIT_WEBSITE_ENABLED', true),
        'max_pages' => (int) env('PROFILE_AUDIT_WEBSITE_MAX_PAGES', 5),
        'max_response_bytes' => (int) env('PROFILE_AUDIT_WEBSITE_MAX_RESPONSE_BYTES', 200000),
        'max_redirects' => (int) env('PROFILE_AUDIT_WEBSITE_MAX_REDIRECTS', 2),
        'timeout' => (int) env('PROFILE_AUDIT_WEBSITE_TIMEOUT', 12),
        'connect_timeout' => (int) env('PROFILE_AUDIT_WEBSITE_CONNECT_TIMEOUT', 4),
        'text_limit' => (int) env('PROFILE_AUDIT_WEBSITE_TEXT_LIMIT', 3500),
        'allow_in_tests' => false,
    ],

    'feature_discovery' => [
        'enabled' => (bool) env('PROFILE_AUDIT_FEATURE_DISCOVERY_ENABLED', true),
        'source_monitor_days' => (int) env('PROFILE_AUDIT_SOURCE_MONITOR_DAYS', 1),
        'comprehensive_refresh_days' => (int) env('PROFILE_AUDIT_COMPREHENSIVE_REFRESH_DAYS', 30),
    ],

    'internal_benchmark' => [
        'enabled' => (bool) env('PROFILE_AUDIT_INTERNAL_BENCHMARK_ENABLED', false),
        'authorized_total_usd' => (float) env('PROFILE_AUDIT_INTERNAL_BENCHMARK_TOTAL_USD', 100.00),
        'daily_limit_usd' => (float) env('PROFILE_AUDIT_INTERNAL_BENCHMARK_DAILY_USD', 20.00),
        'ai_operation_limit_usd' => (float) env('PROFILE_AUDIT_INTERNAL_BENCHMARK_AI_OPERATION_USD', 1.00),
    ],
];
