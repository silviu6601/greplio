<?php

return [
    'registry_version' => env('PROFILE_AUDIT_REGISTRY_VERSION', '2026.12.02.1'),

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
