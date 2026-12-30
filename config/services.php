<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_CALLBACK', '/auth/google/callback'),
        'maps_browser_key' => env('GOOGLE_MAPS_BROWSER_KEY'),
        'places_api_key' => env('GOOGLE_PLACES_API_KEY'),
    ],

    'google_business_profile' => [
        'enabled' => env('GOOGLE_BUSINESS_PROFILE_ENABLED', false),
        'client_id' => env('GOOGLE_BUSINESS_PROFILE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_BUSINESS_PROFILE_REDIRECT_URI'),
        'scopes' => env('GOOGLE_BUSINESS_PROFILE_SCOPES', 'https://www.googleapis.com/auth/business.manage'),
    ],

    /*
     * bundle.social owns Google Business Profile OAuth and token refresh.
     * Phase 2 creates one bundle.social team per customer location and uses the
     * hosted connect flow; Greplio stores only the remote ids it needs.
     */
    'bundle_social' => [
        'base_url' => env('BUNDLE_SOCIAL_BASE_URL', 'https://api.bundle.social'),
        'api_key' => env('BUNDLE_SOCIAL_API_KEY'),
        'enabled' => env('BUNDLE_SOCIAL_ENABLED', false),
        'timeout' => (int) env('BUNDLE_SOCIAL_TIMEOUT', 15),
    ],

    'review_manager' => [
        'auto_sync_enabled' => (bool) env('REVIEW_MANAGER_AUTO_SYNC_ENABLED', false),
        'daily_import_count' => (int) env('REVIEW_MANAGER_DAILY_IMPORT_COUNT', 5),
        'max_import_count' => (int) env('REVIEW_MANAGER_MAX_IMPORT_COUNT', 50),
    ],

    'free_audit' => [
        'enabled' => (bool) env('FREE_AUDIT_CONNECTED_ENABLED', false),
        'connection_ttl_minutes' => (int) env('FREE_AUDIT_CONNECTION_TTL_MINUTES', 30),
        'one_per_location_period_days' => (int) env('FREE_AUDIT_ONE_PER_LOCATION_PERIOD_DAYS', 30),
        // Explicit server-side authorization for repeated audit generation in
        // DEV and admin testing only. Never enable in production.
        'allow_regeneration' => (bool) env('FREE_AUDIT_ALLOW_REGENERATION', false),
    ],

    /*
     * Shared Central Admin AI Brain transport. Credentials reuse the existing
     * Greplio provider keys; feature services never select raw models.
     */
    'ai_brain' => [
        'enabled' => (bool) env('AI_BRAIN_ENABLED', true),
        'research_provider' => env('AI_BRAIN_RESEARCH_PROVIDER', 'openai'),
        'research_model' => env('AI_BRAIN_RESEARCH_MODEL', 'gpt-6.2-astra'),
        // Tasks listed in AiTaskRegistry::PRIVATE_DATA.
        'private_provider' => env('AI_BRAIN_PRIVATE_PROVIDER', 'openai'),
        'private_model' => env('AI_BRAIN_PRIVATE_MODEL', 'gpt-6-luna'),
        'generation_provider' => env('AI_BRAIN_GENERATION_PROVIDER', 'deepseek'),
        'generation_model' => env('AI_BRAIN_GENERATION_MODEL', env('DEEPSEEK_MODEL', 'deepseek-flash')),
        'evaluation_provider' => env('AI_BRAIN_EVALUATION_PROVIDER', env('AI_BRAIN_GENERATION_PROVIDER', 'deepseek')),
        'evaluation_model' => env('AI_BRAIN_EVALUATION_MODEL', env('DEEPSEEK_MODEL', 'deepseek-flash')),
        'research_max_output_tokens' => (int) env('AI_BRAIN_RESEARCH_MAX_OUTPUT_TOKENS', 7000),
        'research_reasoning_effort' => env('AI_BRAIN_RESEARCH_REASONING_EFFORT', 'low'),
        'generation_max_output_tokens' => (int) env('AI_BRAIN_GENERATION_MAX_OUTPUT_TOKENS', 2000),
        'evaluation_max_output_tokens' => (int) env('AI_BRAIN_EVALUATION_MAX_OUTPUT_TOKENS', 4000),
        'generation_reasoning_effort' => env('AI_BRAIN_GENERATION_REASONING_EFFORT', 'low'),
        'evaluation_reasoning_effort' => env('AI_BRAIN_EVALUATION_REASONING_EFFORT', 'low'),
        'research_timeout' => (int) env('AI_BRAIN_RESEARCH_TIMEOUT', 300),
        'generation_timeout' => (int) env('AI_BRAIN_GENERATION_TIMEOUT', 90),
        'max_sources' => (int) env('AI_BRAIN_MAX_SOURCES', 10),
        'max_search_calls' => (int) env('AI_BRAIN_MAX_SEARCH_CALLS', 6),
        'projected_input_tokens' => (int) env('AI_BRAIN_PROJECTED_INPUT_TOKENS', 30000),
        'budgets' => [
            'per_run' => (float) env('AI_BRAIN_RUN_COST_LIMIT', 1.00),
            'daily' => (float) env('AI_BRAIN_DAILY_COST_LIMIT', 3.00),
            'monthly' => (float) env('AI_BRAIN_MONTHLY_COST_LIMIT', 30.00),
        ],
        'review_reply_fixtures' => [
            [
                'key' => 'positive',
                'review' => 'The team was friendly, explained everything clearly and made the visit easy.',
                'rating' => 5,
                'language' => 'English',
                'business_name' => 'Riverside Dental',
            ],
            [
                'key' => 'negative',
                'review' => 'I waited forty minutes and nobody explained the delay. The appointment felt rushed.',
                'rating' => 2,
                'language' => 'English',
                'business_name' => 'Riverside Dental',
            ],
            [
                'key' => 'rating_only',
                'review' => '',
                'rating' => 4,
                'language' => 'English',
                'business_name' => 'Riverside Dental',
            ],
            [
                'key' => 'spanish',
                'review' => 'El trato fue amable y explicaron todo con paciencia.',
                'rating' => 5,
                'language' => 'Spanish',
                'business_name' => 'Riverside Dental',
            ],
        ],
        'providers' => [
            'openai' => [
                'api_key' => env('GREPLIO_OPENAI_API_KEY', env('OPENAI_API_KEY')),
                'base_url' => env('GREPLIO_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
                'protocol' => 'responses',
                'structured_protocol' => 'chat_completions',
                'chat_max_tokens_parameter' => 'max_completion_tokens',
                'chat_supports_temperature' => false,
                // Approved for identifiable reviews and private business data (owner, BUSINESS-TWIN-03.3):
                // no training by default, abuse logs up to 30 days, DPA part of the Services Agreement.
                'private_data' => (bool) env('AI_BRAIN_OPENAI_PRIVATE_DATA', true),
                // What the admin may select. Limits are null where the provider's page was not verified.
                'model_pricing' => [
                    'gpt-6-luna' => ['pricing_version' => 'openai-2026-12-30', 'input_cache_hit_per_1m' => ['peak' => 0.01, 'offpeak' => 0.01], 'input_cache_miss_per_1m' => ['peak' => 0.10, 'offpeak' => 0.10], 'output_per_1m' => ['peak' => 0.50, 'offpeak' => 0.50]],
                    'gpt-6.1-terra' => ['pricing_version' => 'openai-2026-12-30', 'input_cache_hit_per_1m' => ['peak' => 0.05, 'offpeak' => 0.05], 'input_cache_miss_per_1m' => ['peak' => 1.00, 'offpeak' => 1.00], 'output_per_1m' => ['peak' => 5.00, 'offpeak' => 5.00]],
                ],
                'models' => [
                    'gpt-6-luna' => ['name' => 'GPT-6 Luna', 'supports' => ['json', 'reasoning'], 'context' => null, 'max_output' => null, 'verified_at' => '2026-12-30'],
                    'gpt-6.1-terra' => ['name' => 'GPT-6.1 Terra', 'supports' => ['json', 'reasoning'], 'context' => null, 'max_output' => null, 'verified_at' => '2026-12-30'],
                    'gpt-6.2-astra' => ['name' => 'GPT-6.2 Astra', 'supports' => ['json', 'web_search', 'reasoning'], 'context' => null, 'max_output' => null, 'verified_at' => null],
                    'gpt-5.2' => ['name' => 'GPT-5.2', 'supports' => ['json', 'reasoning'], 'context' => null, 'max_output' => null, 'verified_at' => null],
                ],
                'input_price_per_1m' => env('AI_BRAIN_OPENAI_INPUT_PRICE_PER_1M', 8.00),
                'output_price_per_1m' => env('AI_BRAIN_OPENAI_OUTPUT_PRICE_PER_1M', 40.00),
                'pricing_status' => 'configured_estimate',
                'pricing_source' => 'https://openai.com/api/pricing/',
                'pricing_checked_at' => '2026-12-02',
            ],
            'deepseek' => [
                'api_key' => env('DEEPSEEK_API_KEY'),
                'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
                'protocol' => env('DEEPSEEK_PROTOCOL', 'responses'),
                'structured_protocol' => 'chat_completions',
                'chat_max_tokens_parameter' => 'max_tokens',
                'chat_supports_temperature' => true,
                'model' => env('DEEPSEEK_MODEL', 'deepseek-flash'),
                'native_json_schema' => false,
                'thinking_default_enabled' => (bool) env('AI_BRAIN_DEEPSEEK_THINKING_ENABLED', true),
                // Its Open Platform policy allows training on API data unless agreed otherwise in writing.
                'private_data' => (bool) env('AI_BRAIN_DEEPSEEK_PRIVATE_DATA', false),
                // Verified on 2026-12-30: https://api-docs.deepseek.com/quick_start/pricing/
                'models' => [
                    'deepseek-flash' => ['name' => 'DeepSeek V4.1 Flash', 'supports' => ['json', 'vision', 'reasoning'], 'context' => 1000000, 'max_output' => 384000, 'verified_at' => '2026-12-30'],
                    'deepseek-v4-pro' => ['name' => 'DeepSeek V4 Pro', 'supports' => ['json', 'reasoning'], 'context' => 1000000, 'max_output' => 384000, 'verified_at' => '2026-12-30'],
                ],
                'model_pricing' => [
                    'deepseek-flash' => [
                        'pricing_version' => 'deepseek-v4.1-flash-1017',
                        'input_cache_hit_per_1m' => ['peak' => 0.006, 'offpeak' => 0.003],
                        'input_cache_miss_per_1m' => ['peak' => 0.30, 'offpeak' => 0.15],
                        'output_per_1m' => ['peak' => 1.20, 'offpeak' => 0.60],
                    ],
                    'deepseek-v4-pro' => [
                        'pricing_version' => 'deepseek-v4-pro-0813',
                        'input_cache_hit_per_1m' => ['peak' => 0.044, 'offpeak' => 0.022],
                        'input_cache_miss_per_1m' => ['peak' => 1.32, 'offpeak' => 0.66],
                        'output_per_1m' => ['peak' => 3.96, 'offpeak' => 1.98],
                    ],
                ],
                'peak_hours_utc' => ['01:00-04:00', '06:00-10:00'],
                'input_price_per_1m' => env('AI_BRAIN_DEEPSEEK_INPUT_PRICE_PER_1M', 0.30),
                'output_price_per_1m' => env('AI_BRAIN_DEEPSEEK_OUTPUT_PRICE_PER_1M', 1.20),
                'pricing_status' => 'verified_published_peak',
                'pricing_source' => 'https://api-docs.deepseek.com/quick_start/pricing/',
                'pricing_checked_at' => '2026-12-09',
            ],
        ],
    ],

    'business_twin' => [
        'daily_review_depth' => (int) env('BUSINESS_TWIN_DAILY_REVIEW_DEPTH', 10),
        'gap_review_depth' => (int) env('BUSINESS_TWIN_GAP_REVIEW_DEPTH', 20),
        // How long the provider's complete answers are kept before only the results remain.
        'raw_retention_days' => (int) env('BUSINESS_TWIN_RAW_RETENTION_DAYS', 30),
        // Off until the owner decides: turning it on stops daily collection for unsubscribed businesses.
        'require_subscription' => (bool) env('BUSINESS_TWIN_REQUIRE_SUBSCRIPTION', false),
    ],

    'business_manager' => [
        'enabled' => (bool) env('BUSINESS_MANAGER_ENABLED', true),
        'assessment_frequency_days' => (int) env('BUSINESS_MANAGER_ASSESSMENT_FREQUENCY_DAYS', 7),
        'assessment_max_output_tokens' => (int) env('BUSINESS_MANAGER_ASSESSMENT_MAX_OUTPUT_TOKENS', 8000),
        'assessment_reasoning_effort' => env('BUSINESS_MANAGER_ASSESSMENT_REASONING_EFFORT', 'low'),
        'assessment_timeout' => (int) env('BUSINESS_MANAGER_ASSESSMENT_TIMEOUT', 120),
        'assessment_cost_limit' => (float) env('BUSINESS_MANAGER_ASSESSMENT_COST_LIMIT', 0.25),
        'request_expiry_days' => (int) env('BUSINESS_MANAGER_REQUEST_EXPIRY_DAYS', 14),
    ],

    'profile_optimization' => [
        'enabled' => (bool) env('PROFILE_OPTIMIZATION_ENABLED', true),
        'public_write_enabled' => (bool) env('PROFILE_OPTIMIZATION_PUBLIC_WRITE_ENABLED', false),
        'snapshot_ttl_hours' => (int) env('PROFILE_OPTIMIZATION_SNAPSHOT_TTL_HOURS', 24),
        'audit_frequency_days' => (int) env('PROFILE_OPTIMIZATION_AUDIT_FREQUENCY_DAYS', 7),
        'audit_cost_limit_usd' => (float) env('PROFILE_OPTIMIZATION_AUDIT_COST_LIMIT_USD', 1.00),
        'audit_projected_input_tokens' => (int) env('PROFILE_OPTIMIZATION_AUDIT_PROJECTED_INPUT_TOKENS', 7000),
        'audit_max_output_tokens' => (int) env('PROFILE_OPTIMIZATION_AUDIT_MAX_OUTPUT_TOKENS', 6000),
        'provider_content_retention_days' => (int) env('PROFILE_OPTIMIZATION_PROVIDER_RETENTION_DAYS', 30),
        'public_observation_enabled' => (bool) env('PROFILE_OPTIMIZATION_PUBLIC_OBSERVATION_ENABLED', true),
        'request_email_quiet_start' => (int) env('PROFILE_OPTIMIZATION_REQUEST_EMAIL_QUIET_START', 20),
        'request_email_quiet_end' => (int) env('PROFILE_OPTIMIZATION_REQUEST_EMAIL_QUIET_END', 8),
        'request_reminder_after_hours' => (int) env('PROFILE_OPTIMIZATION_REQUEST_REMINDER_AFTER_HOURS', 48),
        'request_reminder_limit' => (int) env('PROFILE_OPTIMIZATION_REQUEST_REMINDER_LIMIT', 1),
    ],

    'dataforseo' => [
        'base_url' => env('DATAFORSEO_BASE_URL', 'https://api.dataforseo.com'),
        // Emergency stop: no chargeable request leaves this environment while true.
        'spending_paused' => (bool) env('DATAFORSEO_SPENDING_PAUSED', false),
        // "standard" queues map searches at under a third of the live price; validate before switching.
        'maps_mode' => env('DATAFORSEO_MAPS_MODE', 'live'),
        'standard_wait_seconds' => (int) env('DATAFORSEO_STANDARD_WAIT_SECONDS', 60),
        'standard_poll_seconds' => (int) env('DATAFORSEO_STANDARD_POLL_SECONDS', 15),
        // Attribution on a shared provider account; APP_ENV does not tell DEV from production here.
        'project' => env('DATAFORSEO_PROJECT', 'greplio'),
        'environment' => env('DATAFORSEO_ENVIRONMENT'),
        // Critical spending alerts are also mailed here when set; otherwise they only reach the log.
        'alert_email' => env('DATAFORSEO_ALERT_EMAIL'),
        'abandon_after_minutes' => (int) env('DATAFORSEO_ABANDON_AFTER_MINUTES', 60),
        // Safeguards against runaway spending, in USD. 0 switches one off.
        'daily_cap_usd' => (float) env('DATAFORSEO_DAILY_CAP_USD', 10),
        'job_cap_usd' => (float) env('DATAFORSEO_JOB_CAP_USD', 4),
        'alert_balance_usd' => (float) env('DATAFORSEO_ALERT_BALANCE_USD', 10),
        'alert_daily_usd' => (float) env('DATAFORSEO_ALERT_DAILY_USD', 5),
        'max_attempts' => (int) env('DATAFORSEO_MAX_ATTEMPTS', 3),
        // How long a bought answer is reused before the same question is bought again.
        'reuse_days' => ['market' => (int) env('DATAFORSEO_REUSE_DAYS', 28), 'listing' => (int) env('DATAFORSEO_LISTING_REUSE_DAYS', 1)],
        'login' => env('DATAFORSEO_LOGIN'),
        'password' => env('DATAFORSEO_PASSWORD'),
        'timeout' => (int) env('DATAFORSEO_TIMEOUT', 30),
        'connect_timeout' => (int) env('DATAFORSEO_CONNECT_TIMEOUT', 5),
        'business_info_live_cost_usd' => (float) env('DATAFORSEO_BUSINESS_INFO_LIVE_COST_USD', 0.0054),
        'maps_live_cost_usd' => (float) env('DATAFORSEO_MAPS_LIVE_COST_USD', 0.002),
    ],

    'prospect_intelligence' => [
        // Growth Audit reports are always presented in English; market intelligence stays local-language.
        'report_language' => 'en',
        'public_enabled' => (bool) env('PROSPECT_PUBLIC_ENABLED', false),
        'rights_confirmed' => (bool) env('PROSPECT_PROVIDER_RIGHTS_CONFIRMED', false),
        'public_path' => env('PROSPECT_PUBLIC_PATH', '/free-business-analysis'),
        'search_limit' => (int) env('PROSPECT_SEARCH_LIMIT', 8),
        'competitor_limit' => (int) env('PROSPECT_COMPETITOR_LIMIT', 3),
        'competitor_enrichment_limit' => (int) env('PROSPECT_COMPETITOR_ENRICHMENT_LIMIT', 8),
        'competitor_relevance_limit' => (int) env('PROSPECT_COMPETITOR_RELEVANCE_LIMIT', 12),
        'competitor_ai_max_output_tokens' => (int) env('PROSPECT_COMPETITOR_AI_MAX_OUTPUT_TOKENS', 3600),
        'competitor_internal_proximity_meters' => (int) env('PROSPECT_COMPETITOR_INTERNAL_PROXIMITY_METERS', 350),
        'estimated_competitor_detail_cost_usd' => (float) env('PROSPECT_COMPETITOR_DETAIL_COST_USD', 0.0054),
        'competitor_ai_cost_limit_usd' => (float) env('PROSPECT_COMPETITOR_AI_COST_LIMIT_USD', 0.08),
        'query_limit' => (int) env('PROSPECT_QUERY_LIMIT', 3),
        'keyword_portfolio_limit' => (int) env('PROSPECT_KEYWORD_PORTFOLIO_LIMIT', 16),
        'search_depth' => (int) env('PROSPECT_SEARCH_DEPTH', 20),
        'report_ttl_days' => (int) env('PROSPECT_REPORT_TTL_DAYS', 14),
        'provider_content_retention_days' => (int) env('PROSPECT_PROVIDER_RETENTION_DAYS', 30),
        'report_cost_limit_usd' => (float) env('PROSPECT_REPORT_COST_LIMIT_USD', 0.05),
        'daily_cost_limit_usd' => (float) env('PROSPECT_DAILY_COST_LIMIT_USD', 0.00),
        'total_cost_limit_usd' => (float) env('PROSPECT_TOTAL_COST_LIMIT_USD', 0.00),
        'estimated_search_cost_usd' => (float) env('PROSPECT_SEARCH_COST_USD', 0.012),
        'estimated_detail_cost_usd' => (float) env('PROSPECT_DETAIL_COST_USD', 0.0054),
        // Google Maps viewport for coordinate searches. Changing it makes new
        // measurements incomparable with stored ones.
        'maps_zoom' => (int) env('PROSPECT_MAPS_ZOOM', 10),
        'estimated_maps_cost_usd' => (float) env('PROSPECT_MAPS_COST_USD', 0.002),
        'estimated_keywords_cost_usd' => (float) env('PROSPECT_KEYWORDS_COST_USD', 0.05),
        'estimated_ads_volume_cost_usd' => (float) env('PROSPECT_ADS_VOLUME_COST_USD', 0.09),
        'estimated_geo_scan_cost_usd' => (float) env('PROSPECT_GEO_SCAN_COST_USD', 0.002),
        'estimated_reviews_cost_usd' => (float) env('PROSPECT_REVIEWS_COST_USD', 0.00075),
        'estimated_posts_cost_usd' => (float) env('PROSPECT_POSTS_COST_USD', 0.00225),
        'keyword_ai_cost_limit_usd' => (float) env('PROSPECT_KEYWORD_AI_COST_LIMIT_USD', 0.02),
        'keyword_classification_total_cost_limit_usd' => (float) env('PROSPECT_KEYWORD_CLASSIFICATION_TOTAL_COST_LIMIT_USD', 0.05),
        'keyword_local_candidates' => (bool) env('PROSPECT_KEYWORD_LOCAL_CANDIDATES', true),
        'keyword_related_enabled' => (bool) env('PROSPECT_KEYWORD_RELATED_ENABLED', true),
        'review_depth' => (int) env('PROSPECT_REVIEW_DEPTH', 50),
        'review_poll_attempts' => (int) env('PROSPECT_REVIEW_POLL_ATTEMPTS', 90),
        'review_theme_ai_cost_limit_usd' => (float) env('PROSPECT_REVIEW_THEME_AI_COST_LIMIT_USD', 0.05),
        'keyword_cache_enabled' => (bool) env('PROSPECT_KEYWORD_CACHE_ENABLED', true),
        'geo_scan_cache_ttl_seconds' => (int) env('PROSPECT_GEO_SCAN_CACHE_TTL_SECONDS', 86400),
        'keyword_cache_ttl_seconds' => (int) env('PROSPECT_KEYWORD_CACHE_TTL_SECONDS', 86400),
        'keyword_classification_max_output_tokens' => (int) env('PROSPECT_KEYWORD_CLASSIFICATION_MAX_OUTPUT_TOKENS', 6000),
        'geo_scan_max_points' => (int) env('PROSPECT_GEO_SCAN_MAX_POINTS', 100),
        'geo_scan_max_radius_meters' => (int) env('PROSPECT_GEO_SCAN_MAX_RADIUS_METERS', 20000),
        'geo_scan_radius_meters' => (int) env('PROSPECT_GEO_SCAN_RADIUS_METERS', 1000),
        'geo_scan_grid_size' => (int) env('PROSPECT_GEO_SCAN_GRID_SIZE', 10),
        'geo_scan_concurrency' => (int) env('PROSPECT_GEO_SCAN_CONCURRENCY', 6),
        'geo_scan_max_per_ring' => (int) env('PROSPECT_GEO_SCAN_MAX_PER_RING', 8),
        'geo_scan_max_rings' => (int) env('PROSPECT_GEO_SCAN_MAX_RINGS', 3),
        'geo_scan_max_depth' => (int) env('PROSPECT_GEO_SCAN_MAX_DEPTH', 20),
        'search_demand_enabled' => (bool) env('PROSPECT_SEARCH_DEMAND_ENABLED', false),
        'ai_visibility_enabled' => (bool) env('PROSPECT_AI_VISIBILITY_ENABLED', false),
        'ai_enabled' => (bool) env('PROSPECT_AI_ENABLED', false),
        'ai_cost_limit_usd' => (float) env('PROSPECT_AI_COST_LIMIT_USD', 1.00),
        'prepared_work_ai_cost_limit_usd' => (float) env('PROSPECT_PREPARED_AI_COST_LIMIT_USD', 0.15),
        'paused' => (bool) env('PROSPECT_PAUSED', false),
        'access_mode' => env('PROSPECT_ACCESS_MODE', 'public'),
        'access_code' => env('PROSPECT_ACCESS_CODE'),
        'dev_internal_validation' => (bool) env('PROSPECT_DEV_INTERNAL_VALIDATION', false),
    ],

    'profile_guard' => [
        'enabled' => (bool) env('PROFILE_GUARD_ENABLED', true),
        'ai_enabled' => (bool) env('PROFILE_GUARD_AI_ENABLED', false),
        'frequency_hours' => (int) env('PROFILE_GUARD_FREQUENCY_HOURS', 24),
        'ai_cost_limit_usd' => (float) env('PROFILE_GUARD_AI_COST_LIMIT_USD', 0.01),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_CALLBACK', '/auth/github/callback'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_CALLBACK', '/auth/facebook/callback'),
    ],

    'twitter-oauth-2' => [
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
        'redirect' => env('TWITTER_CALLBACK', '/auth/twitter-oauth-2/callback'),
    ],

    'linkedin-openid' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        'redirect' => env('LINKEDIN_CALLBACK', '/auth/linkedin-openid/callback'),
    ],

    'bitbucket' => [
        'client_id' => env('BITBUCKET_CLIENT_ID'),
        'client_secret' => env('BITBUCKET_CLIENT_SECRET'),
        'redirect' => env('BITBUCKET_CALLBACK', '/auth/bitbucket/callback'),
    ],

    'gitlab' => [
        'client_id' => env('GITLAB_CLIENT_ID'),
        'client_secret' => env('GITLAB_CLIENT_SECRET'),
        'redirect' => env('GITLAB_CALLBACK', '/auth/gitlab/callback'),
    ],

    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_signing_secret' => env('STRIPE_WEBHOOK_SIGNING_SECRET'),
    ],

    'paddle' => [
        'vendor_id' => env('PADDLE_VENDOR_ID'),
        'client_side_token' => env('PADDLE_CLIENT_SIDE_TOKEN'),
        'vendor_auth_code' => env('PADDLE_VENDOR_AUTH_CODE'),
        'public_key' => env('PADDLE_PUBLIC_KEY'),
        'webhook_secret' => env('PADDLE_WEBHOOK_SECRET'),
        'is_sandbox' => env('PADDLE_IS_SANDBOX', false),
    ],

    'lemon-squeezy' => [
        'api_key' => env('LEMON_SQUEEZY_API_KEY'),
        'store_id' => env('LEMON_SQUEEZY_STORE_ID'),
        'signing_secret' => env('LEMON_SQUEEZY_SIGNING_SECRET'),
        'is_test_mode' => env('LEMON_SQUEEZY_IS_TEST_MODE', false),
    ],

    'creem' => [
        'api_key' => env('CREEM_API_KEY'),
        'webhook_secret' => env('CREEM_WEBHOOK_SECRET'),
        'is_test_mode' => env('CREEM_IS_TEST_MODE', false),
    ],

    'polar' => [
        'access_token' => env('POLAR_ACCESS_TOKEN'),
        'webhook_secret' => env('POLAR_WEBHOOK_SECRET'),
        'is_sandbox' => env('POLAR_IS_SANDBOX', false),
    ],

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],

];
