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
        'validate_review_request_webhook_signature' => env('TWILIO_VALIDATE_REVIEW_REQUEST_WEBHOOK_SIGNATURE', true),
    ],

    'dataforseo' => [
        'login' => env('DATAFORSEO_LOGIN'),
        'password' => env('DATAFORSEO_PASSWORD'),
        'base_url' => env('DATAFORSEO_BASE_URL', 'https://api.dataforseo.com'),
        'pingback_base_url' => env('DATAFORSEO_PINGBACK_BASE_URL'),
        'debug' => env('GREPLIO_DATAFORSEO_DEBUG', false),
        'log_channel' => env('GREPLIO_DATAFORSEO_LOG_CHANNEL', 'greplio_dataforseo'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
    ],

    'bundle_social' => [
        'base_url' => env('BUNDLE_SOCIAL_BASE_URL', 'https://api.bundle.social'),
        'api_key' => env('BUNDLE_SOCIAL_API_KEY'),
        'webhook_signing_secret' => env('BUNDLE_SOCIAL_WEBHOOK_SIGNING_SECRET'),
        /*
         * Greplio corporate marketing uses its own bundle.social team. The
         * customer-facing Google Business connection keeps using the
         * per-workspace team resolution in SocialWorkspaceResolver.
         */
        'marketing_team_id' => env('BUNDLE_SOCIAL_TEAM_ID'),
        'marketing_webhook_secret' => env('BUNDLE_SOCIAL_WEBHOOK_SECRET', env('BUNDLE_SOCIAL_WEBHOOK_SIGNING_SECRET')),
        'enabled' => env('BUNDLE_SOCIAL_ENABLED', false),
        'redirect_url' => env('BUNDLE_SOCIAL_REDIRECT_URL'),
        'client_mode' => env('BUNDLE_SOCIAL_CLIENT_MODE', 'auto'),
    ],

    'greplio' => [
        /*
         * Step 44 — paid-pilot backup contract.
         *
         * `remote_path` points at an already-mounted off-host filesystem
         * (rclone/sshfs/S3-mounted volume). When it is empty, the backup
         * pipeline still runs and reports that off-host copies are not
         * configured. `restore_admin_*` are optional privileged credentials
         * used only for the isolated restore verification; when empty the
         * application database user is used (it needs CREATE/DROP on the
         * `greplio_restore_check_%` scratch schema).
         */
        'backup' => [
            'remote_path' => env('GREPLIO_BACKUP_REMOTE_PATH'),
            'restore_admin_user' => env('GREPLIO_BACKUP_ADMIN_USER'),
            'restore_admin_password' => env('GREPLIO_BACKUP_ADMIN_PASSWORD'),
            'keep_daily' => (int) env('GREPLIO_BACKUP_KEEP_DAILY', 7),
            'keep_weekly' => (int) env('GREPLIO_BACKUP_KEEP_WEEKLY', 4),
            'keep_monthly' => (int) env('GREPLIO_BACKUP_KEEP_MONTHLY', 3),
        ],
        'ai_reply_provider' => env('GREPLIO_AI_REPLY_PROVIDER', 'local'),
        /*
         * Step 25C — production review-reply engine selection.
         *
         * intelligence = the approved vNext engine (GreplioAiRouter, task
         *                review_reply, bounded READY/REVISE loop).
         * legacy       = the existing OpenAI review-reply generator, kept as the
         *                rollback path for a staged rollout.
         */
        'review_reply_engine' => env('GREPLIO_REVIEW_REPLY_ENGINE', 'legacy'),
        /*
         * Step 25C — forensic archive identity. The package must state the step
         * that produced it (README, executive summary and MANIFEST all read this
         * one value); a blank value falls back to the current step constant.
         */
        'review_reply_archive' => [
            'step' => env('GREPLIO_REVIEW_REPLY_ARCHIVE_STEP'),
        ],
        /*
         * Step 25C.0 — single allow-listed live regeneration archive path.
         * Never built from request input.
         */
        'review_reply_live_archive_path' => env('GREPLIO_REVIEW_REPLY_LIVE_ARCHIVE_PATH'),
        'review_reply_live_archive_dir' => env('GREPLIO_REVIEW_REPLY_LIVE_ARCHIVE_DIR'),
        /*
         * Step 26A.1 — single allow-listed Customer Issue Intelligence forensic
         * archive. The download endpoint reads this path only, never a request
         * parameter, and the file never lives under public/.
         */
        'customer_issue_archive_path' => env('GREPLIO_CUSTOMER_ISSUE_ARCHIVE_PATH'),
        'customer_issue_archive_dir' => env('GREPLIO_CUSTOMER_ISSUE_ARCHIVE_DIR'),
        'reportability_archive_path' => env('GREPLIO_REPORTABILITY_ARCHIVE_PATH'),
        /*
         * Step 31A — single allow-listed Local Visibility forensic artifact.
         */
        'local_visibility_archive_path' => env('GREPLIO_LOCAL_VISIBILITY_ARCHIVE_PATH'),
        'reportability_archive_dir' => env('GREPLIO_REPORTABILITY_ARCHIVE_DIR'),
        /*
         * Step 27A.1 — the frozen policy-pack version a benchmark is pinned to.
         * Empty means "use the most recently frozen pack".
         */
        'reportability_policy_pack_version' => env('GREPLIO_REPORTABILITY_POLICY_PACK_VERSION'),
        /*
         * Step 27B — the canonical Reportability Intelligence switch. When it is
         * on, Reportable Reviews reads the validated vNext decision and the
         * legacy classification stays in the database for audit/rollback only.
         */
        'reportability_canonical_enabled' => env('GREPLIO_REPORTABILITY_CANONICAL_ENABLED', false),
        'reportability_auto_analyze_enabled' => env('GREPLIO_REPORTABILITY_AUTO_ANALYZE_ENABLED', true),
        /*
         * Step 28A — the Google Profile Optimization Playbook. Refresh stays
         * operator-only; per-location analysis always reads the frozen or
         * bundled structured guidance and never browses the web.
         */
        'google_profile_playbook_version' => env('GREPLIO_GOOGLE_PROFILE_PLAYBOOK_VERSION'),
        'google_profile_playbook_refresh_enabled' => env('GREPLIO_GOOGLE_PROFILE_PLAYBOOK_REFRESH_ENABLED', false),
        'google_profile_playbook_refresh_days' => env('GREPLIO_GOOGLE_PROFILE_PLAYBOOK_REFRESH_DAYS', 30),
        'google_profile_manager_archive_path' => env('GREPLIO_GOOGLE_PROFILE_MANAGER_ARCHIVE_PATH'),
        'google_profile_manager_archive_dir' => env('GREPLIO_GOOGLE_PROFILE_MANAGER_ARCHIVE_DIR'),
        /*
         * Step 28B — the canonical Profile Health decision layer. When it is on,
         * Google Profile Health reads the stored Profile Manager plans (one row
         * per location); off restores the legacy flat checklist. The legacy
         * data itself is never deleted.
         */
        'google_profile_manager_canonical_enabled' => env('GREPLIO_GOOGLE_PROFILE_MANAGER_CANONICAL_ENABLED', false),
        /*
         * Step 29A — Content Ideas is the canonical "what to post next"
         * workflow. Off restores the legacy Suggestions page (rollback only);
         * stored Content Ideas are never deleted.
         */
        'content_ideas_enabled' => env('GREPLIO_CONTENT_IDEAS_ENABLED', true),
        /*
         * Step 46 — failure-storm guard. After a truthful failed analysis for an
         * UNCHANGED source fingerprint, do not let the scheduler re-dispatch the
         * same work every run; wait this long before trying again.
         */
        'content_ideas_failure_cooldown_hours' => (int) env('GREPLIO_CONTENT_IDEAS_FAILURE_COOLDOWN_HOURS', 6),
        'ai_reply_model' => env('GREPLIO_AI_REPLY_MODEL'),
        'reply_draft_provider' => env('GREPLIO_REPLY_DRAFT_PROVIDER', 'rule_based'),
        'openai_api_key' => env('GREPLIO_OPENAI_API_KEY', env('OPENAI_API_KEY')),
        'greplio_openai_model' => env('GREPLIO_OPENAI_MODEL'),
        'openai_reply_model' => env('GREPLIO_OPENAI_REPLY_MODEL', env('GREPLIO_OPENAI_MODEL')),
        'openai_base_url' => env('GREPLIO_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'openai_reply_reasoning_effort' => env('GREPLIO_OPENAI_REPLY_REASONING_EFFORT', 'low'),
        'openai_reply_max_output_tokens' => env('GREPLIO_OPENAI_REPLY_MAX_OUTPUT_TOKENS'),
        'openai_reply_timeout' => env('GREPLIO_OPENAI_REPLY_TIMEOUT', 20),
        'openai_reply_connect_timeout' => env('GREPLIO_OPENAI_REPLY_CONNECT_TIMEOUT', 5),
        'openai_reply_max_attempts' => env('GREPLIO_OPENAI_REPLY_MAX_ATTEMPTS', 3),
        'openai_reply_retry_base_delay_ms' => env('GREPLIO_OPENAI_REPLY_RETRY_BASE_DELAY_MS', 750),
        'openai_reply_retry_max_delay_ms' => env('GREPLIO_OPENAI_REPLY_RETRY_MAX_DELAY_MS', 30000),
        'openai_reply_retry_sleep' => env('GREPLIO_OPENAI_REPLY_RETRY_SLEEP', true),
        'openai_reply_batch_delay_ms' => env('GREPLIO_OPENAI_REPLY_BATCH_DELAY_MS', 0),
        'openai_reply_critique_enabled' => env('GREPLIO_OPENAI_REPLY_CRITIQUE_ENABLED', false), // deprecated: critique loop removed
        'openai_reply_critique_max_attempts' => env('GREPLIO_OPENAI_REPLY_CRITIQUE_MAX_ATTEMPTS', 1), // deprecated
        'openai_reply_critique_pass_threshold' => env('GREPLIO_OPENAI_REPLY_CRITIQUE_PASS_THRESHOLD', 7), // deprecated
        'ai_reply_drafts_enabled' => env('GREPLIO_AI_REPLY_DRAFTS_ENABLED', false),
        'ai_reply_prompt_version' => env('GREPLIO_AI_REPLY_PROMPT_VERSION', 'v1'),
        'ai_reply_max_length' => env('GREPLIO_AI_REPLY_MAX_LENGTH'),
        'store_provider_raw_payloads' => env('GREPLIO_STORE_PROVIDER_RAW_PAYLOADS', true),
        'provider_raw_payload_retention_days' => env('GREPLIO_PROVIDER_RAW_PAYLOAD_RETENTION_DAYS', 180),
        'show_raw_provider_payloads' => env('GREPLIO_SHOW_RAW_PROVIDER_PAYLOADS', false),
        'daily_review_sync_enabled' => env('GREPLIO_DAILY_REVIEW_SYNC_ENABLED', true),
        'daily_business_profile_sync_enabled' => env('GREPLIO_DAILY_BUSINESS_PROFILE_SYNC_ENABLED', true),
        'daily_sync_time' => env('GREPLIO_DAILY_SYNC_TIME', '02:00'),
        'google_review_policy_refresh_enabled' => env('GREPLIO_GOOGLE_REVIEW_POLICY_REFRESH_ENABLED', false),
        'google_review_policy_refresh_days' => env('GREPLIO_GOOGLE_REVIEW_POLICY_REFRESH_DAYS', 7),
        'google_review_policy_stale_days' => env('GREPLIO_GOOGLE_REVIEW_POLICY_STALE_DAYS', 7),
        'review_reportability_ai_enabled' => env('GREPLIO_REVIEW_REPORTABILITY_AI_ENABLED', false),
        'review_reportability_provider' => env('GREPLIO_REVIEW_REPORTABILITY_PROVIDER', 'deterministic'),
        'review_reportability_model' => env('GREPLIO_OPENAI_REPORTABILITY_MODEL'),
        'review_reportability_prompt_version' => env('GREPLIO_REVIEW_REPORTABILITY_PROMPT_VERSION', 'v2'),
        'review_reportability_max_output_tokens' => env('GREPLIO_OPENAI_REPORTABILITY_MAX_OUTPUT_TOKENS'),
        'review_reportability_reasoning_effort' => env('GREPLIO_OPENAI_REPORTABILITY_REASONING_EFFORT'),
        'location_seo_enabled' => env('GREPLIO_LOCATION_SEO_ENABLED', true),
        'location_seo_ai_enabled' => env('GREPLIO_LOCATION_SEO_AI_ENABLED', true),
        'location_seo_provider' => env('GREPLIO_LOCATION_SEO_PROVIDER', 'openai'),
        'location_seo_model' => env('GREPLIO_LOCATION_SEO_MODEL', env('GREPLIO_OPENAI_MODEL')),
        'location_seo_openai_timeout' => env('GREPLIO_LOCATION_SEO_OPENAI_TIMEOUT', 25),
        'location_seo_openai_connect_timeout' => env('GREPLIO_LOCATION_SEO_OPENAI_CONNECT_TIMEOUT', 5),
        'location_seo_openai_retries' => env('GREPLIO_LOCATION_SEO_OPENAI_RETRIES', 1),
        'location_seo_openai_max_output_tokens' => env('GREPLIO_LOCATION_SEO_OPENAI_MAX_OUTPUT_TOKENS'),
        'location_seo_openai_reasoning_effort' => env('GREPLIO_LOCATION_SEO_OPENAI_REASONING_EFFORT', 'low'),
        'location_seo_prompt_version' => env('GREPLIO_LOCATION_SEO_PROMPT_VERSION', 'v1'),
        'google_post_text_model' => env('GREPLIO_GOOGLE_POST_TEXT_MODEL', env('GREPLIO_LOCATION_SEO_MODEL', env('GREPLIO_OPENAI_MODEL', 'gpt-4.1-mini'))),
        'google_post_text_prompt_version' => env('GREPLIO_GOOGLE_POST_TEXT_PROMPT_VERSION', 'v1'),
        'google_post_image_model' => env('GREPLIO_GOOGLE_POST_IMAGE_MODEL', 'gpt-image-2'),
        'google_post_image_output_format' => env('GREPLIO_GOOGLE_POST_IMAGE_OUTPUT_FORMAT', 'png'),
        'google_post_image_size' => env('GREPLIO_GOOGLE_POST_IMAGE_SIZE', '1024x1024'),
        'google_post_image_quality' => env('GREPLIO_GOOGLE_POST_IMAGE_QUALITY', 'high'),
        'google_post_ai_timeout' => env('GREPLIO_GOOGLE_POST_AI_TIMEOUT', 180),
        'google_post_ai_connect_timeout' => env('GREPLIO_GOOGLE_POST_AI_CONNECT_TIMEOUT', 5),
        'google_post_ai_max_attempts' => env('GREPLIO_GOOGLE_POST_AI_MAX_ATTEMPTS', 2),
        'google_post_ai_max_output_tokens' => env('GREPLIO_GOOGLE_POST_AI_MAX_OUTPUT_TOKENS', 1200),
        'google_post_image_max_total_attempts' => env('GREPLIO_GOOGLE_POST_IMAGE_MAX_TOTAL_ATTEMPTS', 3),
        'google_post_image_max_generations_per_post' => env('GREPLIO_GOOGLE_POST_IMAGE_MAX_GENERATIONS_PER_POST', 2),
        'google_post_pixel_verification_enabled' => env('GREPLIO_GOOGLE_POST_PIXEL_VERIFICATION_ENABLED', true),
        'google_post_vision_model' => env('GREPLIO_GOOGLE_POST_VISION_MODEL', 'gpt-4.1'),
        'google_post_vision_detail' => env('GREPLIO_GOOGLE_POST_VISION_DETAIL', 'high'),
        'google_post_vision_timeout' => env('GREPLIO_GOOGLE_POST_VISION_TIMEOUT', 120),
        'google_post_vision_connect_timeout' => env('GREPLIO_GOOGLE_POST_VISION_CONNECT_TIMEOUT', 10),
        'visual_semantic_scorer' => [
            'local_siglip2_enabled' => env('GREPLIO_VISUAL_SEMANTIC_SCORER_LOCAL_SIGLIP2_ENABLED', false),
            'python_binary' => env('GREPLIO_VISUAL_SEMANTIC_SCORER_PYTHON_BINARY', 'python3'),
            'siglip2_model_path' => env('GREPLIO_VISUAL_SEMANTIC_SCORER_SIGLIP2_MODEL_PATH', ''),
            'script_path' => env('GREPLIO_VISUAL_SEMANTIC_SCORER_SCRIPT_PATH', ''),
        ],
        'location_seo_expert_mode_enabled' => env('GREPLIO_LOCATION_SEO_EXPERT_MODE_ENABLED', true),
        'location_seo_expert_prompt_version' => env('GREPLIO_LOCATION_SEO_EXPERT_PROMPT_VERSION', 'v1'),
        'location_seo_daily_enabled' => env('GREPLIO_LOCATION_SEO_DAILY_ENABLED', true),
        'location_seo_daily_time' => env('GREPLIO_LOCATION_SEO_DAILY_TIME', '03:00'),
        'location_seo_post_depth' => env('GREPLIO_LOCATION_SEO_POST_DEPTH', 10),
        'location_seo_raw_retention_days' => env('GREPLIO_LOCATION_SEO_RAW_RETENTION_DAYS', 180),
        'location_seo_event_intelligence_enabled' => env('GREPLIO_LOCATION_SEO_EVENT_INTELLIGENCE_ENABLED', true),
        'location_seo_event_lookahead_days' => env('GREPLIO_LOCATION_SEO_EVENT_LOOKAHEAD_DAYS', 45),

        'risk_triage_ai_enabled' => env('GREPLIO_RISK_TRIAGE_AI_ENABLED', false),
        'risk_triage_model' => env('GREPLIO_OPENAI_RISK_TRIAGE_MODEL'),
        'risk_triage_max_output_tokens' => env('GREPLIO_OPENAI_RISK_TRIAGE_MAX_OUTPUT_TOKENS'),
        'risk_triage_reasoning_effort' => env('GREPLIO_OPENAI_RISK_TRIAGE_REASONING_EFFORT'),
        'location_seo_event_search_provider' => env('GREPLIO_LOCATION_SEO_EVENT_SEARCH_PROVIDER', 'dataforseo'),
        'location_seo_event_search_daily_enabled' => env('GREPLIO_LOCATION_SEO_EVENT_SEARCH_DAILY_ENABLED', true),
        'location_seo_event_search_max_results' => env('GREPLIO_LOCATION_SEO_EVENT_SEARCH_MAX_RESULTS', 10),
        'location_seo_seasonal_calendar_enabled' => env('GREPLIO_LOCATION_SEO_SEASONAL_CALENDAR_ENABLED', true),
        'location_seo_local_event_refresh_days' => env('GREPLIO_LOCATION_SEO_LOCAL_EVENT_REFRESH_DAYS', 7),
        'location_seo_event_raw_retention_days' => env('GREPLIO_LOCATION_SEO_EVENT_RAW_RETENTION_DAYS', 90),
        'location_billing_default_max_locations' => env('GREPLIO_LOCATION_BILLING_DEFAULT_MAX_LOCATIONS', 0),

        /*
         * Step 3D.1 — Content Manager background automation.
         *
         * Conservative by default: automation is OFF until
         * GREPLIO_CONTENT_MANAGER_AUTOMATION_ENABLED=true. A controlled
         * rollout can list tenant UUIDs (comma separated) in
         * GREPLIO_CONTENT_MANAGER_AUTOMATION_TENANTS; when empty, the global
         * gate applies to every tenant. Business code reads this config only
         * (never APP_ENV === production checks).
         */
        'content_manager_automation_enabled' => env('GREPLIO_CONTENT_MANAGER_AUTOMATION_ENABLED', false),
        'content_manager_automation_tenants' => env('GREPLIO_CONTENT_MANAGER_AUTOMATION_TENANTS', ''),
        'content_manager_max_new_posts_per_run' => env('GREPLIO_CONTENT_MANAGER_MAX_NEW_POSTS_PER_RUN', 5),
        'content_manager_cooldowns' => [
            // Transient provider / storage failures retry after 24h.
            'transient_provider_hours' => env('GREPLIO_CONTENT_MANAGER_TRANSIENT_COOLDOWN_HOURS', 24),
            // No-safe-content / grounding / validation / configuration
            // failures get a long cooldown and are never AI-hammered.
            'permanent_days' => env('GREPLIO_CONTENT_MANAGER_PERMANENT_COOLDOWN_DAYS', 7),
        ],

        /*
         * Step 4A — Local Visibility & Competitor Evidence Foundation.
         *
         * Conservative, controlled, evidence-first: no scheduler, no
         * recurring tracking. Scans run only through the explicitly scoped
         * `greplio:local-visibility:scan` command (required tenant +
         * location). Provider: DataForSEO Google Maps SERP Live Advanced
         * (deterministic local result evidence, no AI).
         */
        'local_visibility' => [
            'provider' => env('GREPLIO_LOCAL_VISIBILITY_PROVIDER', 'dataforseo'),
            /*
             * Step 4A.1 automation gate.
             *
             * PRODUCTION DEFAULT: false. DEV may enable only with real
             * provider credentials and a controlled reference tenant. The
             * weekly dispatcher and the per-location job both re-check this
             * gate and refuse provider work while it is false. No APP_ENV
             * checks exist inside business logic.
             */
            'enabled' => env('GREPLIO_LOCAL_VISIBILITY_ENABLED', false),
            /*
             * Optional tenant allowlist during rollout (comma-separated
             * tenant UUIDs). Empty = all tenants are eligible once the gate
             * is enabled.
             */
            'tenant_allowlist' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('GREPLIO_LOCAL_VISIBILITY_TENANTS', '')),
            ))),
            /*
             * Step 31B — the all-location KISS experience is the canonical
             * Local Visibility page. Turning this off restores the previous
             * dense single-location report as the rollback path.
             */
            'vnext_enabled' => env('GREPLIO_LOCAL_VISIBILITY_VNEXT_ENABLED', true),
            'refresh_cadence_days' => (int) env('GREPLIO_LOCAL_VISIBILITY_REFRESH_DAYS', 7),
            'weekly_schedule_day' => (int) env('GREPLIO_LOCAL_VISIBILITY_WEEKLY_DAY', 1),
            'weekly_schedule_at' => env('GREPLIO_LOCAL_VISIBILITY_WEEKLY_AT', '04:00'),
            'max_terms_per_location' => env('GREPLIO_LOCAL_VISIBILITY_MAX_TERMS', 5),
            /*
             * Step 4C — subordinate cost-control gate for the BACKGROUND
             * AI manager analysis hook (weekly chain only). Default false;
             * controlled command-line preparation is unaffected.
             */
            'ai_manager_enabled' => env('GREPLIO_LOCAL_VISIBILITY_AI_MANAGER_ENABLED', false),
            /*
             * Bounded retry cooldown for a FAILED AI analysis fingerprint
             * (background chain): the same fingerprint cannot hammer
             * DeepSeek every scheduler run.
             */
            'ai_failure_cooldown_hours' => (int) env('GREPLIO_LOCAL_VISIBILITY_AI_FAILURE_COOLDOWN_HOURS', 24),
            'maps_live_depth' => env('GREPLIO_LOCAL_VISIBILITY_DEPTH', 100),
            /*
             * Step 16A — agency + franchise command center aggregation.
             * Scheduled read-model refresh only; the command center page
             * always reads persisted state. Explicit command invocation
             * works regardless of this gate.
             */
            'agency' => [
                'enabled' => env('GREPLIO_AGENCY_ENABLED', false),
            ],
            /*
             * Step 17A — outcome intelligence. Optional AI executive summary
             * is OFF by default; deterministic facts/patterns never depend
             * on AI. Unchanged fingerprint => 0 AI calls.
             */
            'outcome_intelligence' => [
                'ai_summary_enabled' => env('GREPLIO_OUTCOME_AI_SUMMARY_ENABLED', false),
            ],
            'web_push' => [
                'public_key' => (string) env('GREPLIO_VAPID_PUBLIC_KEY', ''),
                'private_key' => (string) env('GREPLIO_VAPID_PRIVATE_KEY', ''),
                'subject' => (string) env('GREPLIO_VAPID_SUBJECT', 'mailto:notifications@greplio.com'),
            ],
            'sms' => [
                // Greplio system SAFETY cap for team notification SMS (not a
                // commercial quota and never applied to review-request campaigns).
                'max_team_sms_per_hour' => max(1, (int) env('GREPLIO_SMS_MAX_TEAM_PER_HOUR', 20)),
            ],
            // 14z is the deterministic pilot origin: street-level 17z
            // produced degenerate single-result windows for exact-match
            // local terms (observed in the Step 4A pilot), while 14z
            // returns the local market context around the business
            // coordinates.
            'maps_live_zoom' => env('GREPLIO_LOCAL_VISIBILITY_ZOOM', '14z'),
            'search_this_area' => env('GREPLIO_LOCAL_VISIBILITY_SEARCH_THIS_AREA', true),
            'search_places' => env('GREPLIO_LOCAL_VISIBILITY_SEARCH_PLACES', false),
            'language_name' => env('GREPLIO_LOCAL_VISIBILITY_LANGUAGE', 'English'),
            /*
             * Step 4A.1 — deterministic MARKET_REFERENCE origins.
             *
             * One validated provider location_name per pilot city (not an
             * arbitrary street corner). location_code is supported as an
             * alternative. Empty/unlisted cities have NO market reference;
             * the scan refuses rather than inventing one.
             */
            /*
             * Step 31B — one deterministic market reference per city, so every
             * location can be measured from both views ("near your business"
             * and "across your area"). DataForSEO location_name semantics;
             * at most one reference per location, never a geo-grid.
             */
            'market_references' => [
                'jersey city' => 'Jersey City,New Jersey,United States',
                'new york' => 'New York,New York,United States',
                'iași' => 'Iași,Romania',
                'iasi' => 'Iași,Romania',
            ],
            'market_location_codes' => [],
        ],

        /*
         * Step 6A — Review Growth + Issue -> Action -> Outcome V1.
         *
         * Deterministic detection is always free (0 AI). The refresh
         * scheduler gate defaults false; DEV runs the controlled command.
         * AI copy generation for neutral review requests is a separate
         * subordinate gate (default false).
         */
        'review_growth' => [
            'enabled' => env('GREPLIO_REVIEW_GROWTH_ENABLED', false),
            'ai_copy_enabled' => env('GREPLIO_REVIEW_GROWTH_AI_COPY_ENABLED', false),
            'default_channel' => env('GREPLIO_REVIEW_GROWTH_DEFAULT_CHANNEL', 'email'),
            'campaign_duration_days' => (int) env('GREPLIO_REVIEW_GROWTH_CAMPAIGN_DURATION_DAYS', 30),
            'low_velocity_threshold' => max(1, (int) env('GREPLIO_REVIEW_GROWTH_LOW_VELOCITY_THRESHOLD', 5)),
            'issue_min_current_reviews' => max(2, (int) env('GREPLIO_REVIEW_GROWTH_ISSUE_MIN_CURRENT', 2)),
            'refresh_time' => env('GREPLIO_REVIEW_GROWTH_REFRESH_TIME', '04:30'),
            'min_eligible_recipients' => max(1, (int) env('GREPLIO_REVIEW_GROWTH_MIN_ELIGIBLE_RECIPIENTS', 3)),
            /*
             * Step 32C — Review Growth Manager (shadow) evidence + safety gates.
             * Thresholds only decide whether an action may be *considered*; the
             * manager still reasons inside that evidence and may return MONITOR.
             */
            'manager' => [
                'min_competitor_occurrences' => max(2, (int) env('GREPLIO_REVIEW_GROWTH_MIN_COMPETITOR_OCCURRENCES', 3)),
                'min_rating_gap' => (float) env('GREPLIO_REVIEW_GROWTH_MIN_RATING_GAP', 0.3),
                'max_review_ratio_vs_competitor_median' => (float) env('GREPLIO_REVIEW_GROWTH_MAX_REVIEW_RATIO_VS_COMPETITOR_MEDIAN', 0.6),
                'max_velocity_ratio_vs_previous' => (float) env('GREPLIO_REVIEW_GROWTH_MAX_VELOCITY_RATIO_VS_PREVIOUS', 0.5),
                'review_drought_days' => max(30, (int) env('GREPLIO_REVIEW_GROWTH_REVIEW_DROUGHT_DAYS', 45)),
                'stale_profile_days' => max(14, (int) env('GREPLIO_REVIEW_GROWTH_STALE_PROFILE_DAYS', 45)),
                'min_review_history_rows' => max(1, (int) env('GREPLIO_REVIEW_GROWTH_MIN_REVIEW_HISTORY_ROWS', 2)),
                'min_review_history_days' => max(7, (int) env('GREPLIO_REVIEW_GROWTH_MIN_REVIEW_HISTORY_DAYS', 21)),
                'healthy_reviews_last_30d' => max(1, (int) env('GREPLIO_REVIEW_GROWTH_HEALTHY_REVIEWS_LAST_30D', 5)),
                'review_windows_days' => [30, 90],
                'verification_windows_days' => [30, 60, 90],
            ],
        ],

        /*
         * Step 33A — Reports executive contract (shadow).
         *
         * report_periods: canonical period rules for future production
         * (Monday-start weeks, calendar months, tenant-local timezone).
         * executive: evidence boundaries for the deterministic truth packet
         * and the optional executive summary.
         */
        'reports' => [
            'canonical_weekly_starts_on' => env('GREPLIO_REPORT_WEEK_START', 'monday'),
            'canonical_monthly_is_calendar' => (bool) env('GREPLIO_REPORT_MONTHLY_CALENDAR', true),
            'history_default_limit' => max(5, (int) env('GREPLIO_REPORT_HISTORY_DEFAULT_LIMIT', 10)),
            'legacy_period_types' => ['week', 'month'],
            'executive' => [
                'max_summary_statements' => max(1, (int) env('GREPLIO_REPORT_EXECUTIVE_MAX_STATEMENTS', 3)),
                'min_visibility_observations' => max(2, (int) env('GREPLIO_REPORT_EXECUTIVE_MIN_VISIBILITY_OBSERVATIONS', 2)),
                'min_rating_change' => (float) env('GREPLIO_REPORT_EXECUTIVE_MIN_RATING_CHANGE', 0.1),
                'repeated_issue_min_locations' => max(2, (int) env('GREPLIO_REPORT_EXECUTIVE_REPEATED_ISSUE_MIN_LOCATIONS', 2)),
                'verification_windows_days' => [30, 60, 90],
            ],
        ],

        /*
         * Step 9A — customer/visit data hub.
         *
         * Connector-neutral ingestion API settings. The API is the scalable
         * ingestion path; CSV shares the same normalization/eligibility.
         * Sensitive payload fields are always rejected (no clinical,
         * financial, or purchase-content data is stored).
         */
        'customer_data' => [
            'max_batch_size' => max(1, min(500, (int) env('GREPLIO_CUSTOMER_DATA_MAX_BATCH_SIZE', 100))),
            'max_requests_per_minute' => max(1, (int) env('GREPLIO_CUSTOMER_DATA_MAX_REQUESTS_PER_MINUTE', 120)),
            'stale_after_days' => max(1, (int) env('GREPLIO_CUSTOMER_DATA_STALE_AFTER_DAYS', 30)),
        ],

        /*
         * Step 10A — autonomy controls + Trust Record.
         *
         * Conservative by default. The global gate must be explicitly
         * enabled before ANY autonomous external execution; the review
         * request send gate and provider readiness remain authoritative.
         * Limits protect customers from runaway automation.
         */
        'autonomy' => [
            'enabled' => env('GREPLIO_AUTONOMY_ENABLED', false),
            'max_external_actions_per_run' => max(1, (int) env('GREPLIO_AUTONOMY_MAX_EXTERNAL_ACTIONS_PER_RUN', 20)),
            'circuit_breaker_failures' => max(1, (int) env('GREPLIO_AUTONOMY_CIRCUIT_BREAKER_FAILURES', 3)),
            'default_limits' => [
                'daily_review_requests' => max(1, (int) env('GREPLIO_AUTONOMY_DAILY_REVIEW_REQUESTS', 200)),
                'weekly_review_requests' => max(1, (int) env('GREPLIO_AUTONOMY_WEEKLY_REVIEW_REQUESTS', 1000)),
                'weekly_google_posts' => max(1, (int) env('GREPLIO_AUTONOMY_WEEKLY_GOOGLE_POSTS', 7)),
            ],
        ],

        /*
         * Step 24A — canonical pilot write gate (kill switch).
         *
         * DEFAULT SAFE: closed. While closed, no real Google post, review
         * reply, profile write, review request email or review request SMS can
         * leave Greplio, regardless of which service path invokes it. The
         * gate does not replace human approval, autonomy settings or provider
         * readiness; it is an additional operator-level lock.
         *
         * tenant_allowlist / paused_tenants accept tenant ids or UUIDs.
         */
        'external_writes' => [
            'enabled' => (bool) env('GREPLIO_EXTERNAL_WRITES_ENABLED', false),
            'tenant_allowlist' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('GREPLIO_EXTERNAL_WRITE_TENANTS', '')),
            ))),
            'paused_tenants' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('GREPLIO_EXTERNAL_WRITE_PAUSED_TENANTS', '')),
            ))),
        ],

        /*
         * Step 24A — at-a-glance executive dashboard.
         *
         * When enabled (default), a LIVE workspace (or the sales demo) sees
         * the executive cockpit instead of the previous data-dense dashboard.
         * Pre-live workspaces keep the Step 21A activation experience. Set to
         * false for an immediate rollback to the legacy widget layout.
         */
        'executive_dashboard_enabled' => (bool) env('GREPLIO_EXECUTIVE_DASHBOARD_ENABLED', true),

        /*
         * Step 11A — reputation-driven operations.
         *
         * Deterministic operating defaults, NOT contractual SLAs. Due dates
         * use business days in the location timezone. Reminders are bounded
         * by the escalation service cooldown to avoid spam.
         */
        'operations' => [
            'due_business_days' => [
                'high' => max(1, (int) env('GREPLIO_OPS_DUE_DAYS_HIGH', 1)),
                'medium' => max(1, (int) env('GREPLIO_OPS_DUE_DAYS_MEDIUM', 3)),
                'low' => max(1, (int) env('GREPLIO_OPS_DUE_DAYS_LOW', 7)),
                'normal' => max(1, (int) env('GREPLIO_OPS_DUE_DAYS_NORMAL', 7)),
            ],
            'default_owner_user_id' => (int) env('GREPLIO_OPS_DEFAULT_OWNER_USER_ID', 0),
            'due_soon_hours' => max(1, (int) env('GREPLIO_OPS_DUE_SOON_HOURS', 24)),
            'reminder_cooldown_hours' => max(1, (int) env('GREPLIO_OPS_REMINDER_COOLDOWN_HOURS', 24)),
            'outcome_window_days' => max(7, (int) env('GREPLIO_OPS_OUTCOME_WINDOW_DAYS', 30)),
        ],

        /*
         * Step 12A — go-live / portfolio activation.
         */
        'go_live' => [
            'bulk_import_max_rows' => max(1, min(500, (int) env('GREPLIO_GO_LIVE_BULK_IMPORT_MAX_ROWS', 100))),
            'activation_queued' => env('GREPLIO_GO_LIVE_ACTIVATION_QUEUED', true),
            'nba_setup_candidates' => (bool) env('GREPLIO_GO_LIVE_NBA_SETUP_CANDIDATES', false),
        ],

        /*
         * Step 14A — multi-source reputation intelligence.
         *
         * Google remains the primary action channel. New external sources
         * are READ / INTELLIGENCE FIRST; provider-specific gates default
         * OFF until controlled validation. Credentials are customer-provided
         * and stored via existing encrypted settings (never logged).
         */
        'reputation_sources' => [
            'yelp' => [
                'enabled' => (bool) env('GREPLIO_YELP_REVIEWS_ENABLED', false),
                'api_key' => (string) env('GREPLIO_YELP_FUSION_API_KEY', ''),
                'sync_cadence_minutes' => max(60, (int) env('GREPLIO_YELP_SYNC_CADENCE_MINUTES', 1440)),
            ],
            'fake' => [
                'enabled' => (bool) env('GREPLIO_FAKE_REVIEWS_ENABLED', true),
            ],
            'divergence_threshold' => 1.0,
        ],

        /*
         * Step 8A — Customer audience + compliant review-growth activation.
         *
         * Deterministic audience eligibility and campaign preparation are
         * always available. Actual external sends (email/SMS) are gated by
         * GREPLIO_REVIEW_REQUEST_SENDING_ENABLED (default false) AND explicit
         * human approval on the campaign. No APP_ENV business logic.
         */
        'review_request_sending' => [
            'enabled' => env('GREPLIO_REVIEW_REQUEST_SENDING_ENABLED', false),
            'recipient_cooldown_days' => max(1, (int) env('GREPLIO_REVIEW_REQUEST_RECIPIENT_COOLDOWN_DAYS', 90)),
            'quiet_hours_start' => env('GREPLIO_REVIEW_REQUEST_QUIET_HOURS_START', '09:00'),
            'quiet_hours_end' => env('GREPLIO_REVIEW_REQUEST_QUIET_HOURS_END', '19:00'),
            'campaign_batch_size' => max(1, (int) env('GREPLIO_REVIEW_REQUEST_CAMPAIGN_BATCH_SIZE', 100)),
        ],

        /*
         * Shared Greplio AI manager routing.
         *
         * Managers request business tasks (see App\Constants\GreplioAiTask)
         * through GreplioAiRouter and never touch a provider directly.
         *
         * DEV default: DeepSeek Flash (deepseek-v4-flash) via the configured
         * DeepSeek OpenAI-compatible endpoint/protocol. Production sets
         * GREPLIO_AI_MANAGER_PROVIDER=openai to route text tasks to OpenAI.
         * There is intentionally NO automatic fallback chain: a configured
         * provider failure fails safely and visibly instead of silently
         * spending on another provider.
         *
         * Per-task overrides are reserved for the future (provider and/or
         * model per task). Example:
         * 'tasks' => [
         *     'google_post_copy' => ['provider' => 'deepseek', 'model' => 'deepseek-v4-flash'],
         * ],
         */
        'ai_manager' => [
            'provider' => env('GREPLIO_AI_MANAGER_PROVIDER', 'deepseek'),
            /*
             * Per-task overrides. google_post_copy is the first manager task
             * with a task-specific output budget: 2000 tokens is the proven
             * reliable bound for DeepSeek Flash (its output_tokens include
             * reasoning tokens; smaller budgets produced reasoning-only
             * responses). Providers may add 'provider'/'model' overrides here
             * in the future without touching manager code.
             */
            'tasks' => [
                'google_post_copy' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_GOOGLE_POST_COPY_MAX_OUTPUT_TOKENS', 2000),
                ],
                /*
                 * Step 4B.2 — short structured manager reasoning.
                 *
                 * DeepSeek Flash output_tokens INCLUDE reasoning tokens; the
                 * proven safe floor from Step 3B.2 was ~1200-2000. The
                 * manager_reasoning task is intentionally bounded below the
                 * Google-post budget but high enough that reasoning cannot
                 * exhaust the budget before visible output (short JSON
                 * schema, no essays).
                 */
                'manager_reasoning' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_MANAGER_REASONING_MAX_OUTPUT_TOKENS', 2000),
                ],
                /*
                 * Step 25A.2 / 25B.2 — review_reply task (vNext benchmark and
                 * future production reply engine). Reasoning models count
                 * reasoning tokens inside output_tokens, so every budget is
                 * environment-driven instead of hardcoded in application code.
                 * max_generations bounds the GENERATOR → QUALITY DIRECTOR loop;
                 * the final quality-director selection runs only when that
                 * limit is reached without a READY decision.
                 */
                /*
                 * Step 25B.3 — benchmark-only blind A/B judge. It is
                 * deliberately a separate task so the blind judge can run on a
                 * DIFFERENT provider/model from the generator and the quality
                 * director (independence), configured entirely from .env.
                 */
                'review_reply_blind_judge' => [
                    'provider' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_JUDGE_PROVIDER', 'openai'),
                    // Empty means "use the selected provider's configured model".
                    'model' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_JUDGE_MODEL', ''),
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_JUDGE_MAX_OUTPUT_TOKENS', 1200),
                    // Empty means "omit the parameter" — some non-reasoning
                    // models reject reasoning.effort with a 400.
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_JUDGE_REASONING_EFFORT', ''),
                ],
                'review_reply' => [
                    'max_generations' => max(1, (int) env('GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS', 5)),
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_OUTPUT_TOKENS', 3000),
                    'judge_max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_JUDGE_MAX_OUTPUT_TOKENS', 4000),
                    'selector_max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_SELECTOR_MAX_OUTPUT_TOKENS', 1500),
                    'blind_max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_BLIND_MAX_OUTPUT_TOKENS', 1200),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_REVIEW_REPLY_REASONING_EFFORT', 'low'),
                ],
                /*
                 * Step 26A — Customer Issue Intelligence (shadow) and the
                 * Customer Recovery Playbook extraction. Provider/model are
                 * inherited from the AI manager defaults (DEV: DeepSeek
                 * deepseek-v4-pro); only the output budgets live here.
                 */
                'customer_issue_intelligence' => [
                    /*
                     * DeepSeek reasoning tokens count inside output_tokens: a
                     * small budget produces an "incomplete / max_output_tokens"
                     * response with no visible JSON. 6000 is the proven safe
                     * floor for this reasoning task.
                     */
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_CUSTOMER_ISSUE_MAX_OUTPUT_TOKENS', 6000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_CUSTOMER_ISSUE_REASONING_EFFORT', 'low'),
                ],
                /*
                 * Step 27A — reportability intelligence is a bounded reasoning
                 * task: the answer is a short structured verdict, never an
                 * essay, so the budget stays well below the recovery tasks.
                 */
                'reportability_intelligence' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_REPORTABILITY_MAX_OUTPUT_TOKENS', 4000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_REPORTABILITY_REASONING_EFFORT', 'low'),
                ],
                /*
                 * Step 28A — Google Profile Manager Intelligence (shadow). One
                 * structured prioritized plan per location: small JSON, bounded
                 * reasoning, provider/model inherited from the AI manager.
                 */
                'google_profile_manager' => [
                    /*
                     * DeepSeek reasoning tokens count inside output_tokens: the
                     * whole-location plan is longer than one small verdict, so
                     * the budget matches the other reasoning tasks (6000). A
                     * smaller budget returns "incomplete / max_output_tokens"
                     * with no visible JSON.
                     */
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_GOOGLE_PROFILE_MANAGER_MAX_OUTPUT_TOKENS', 8000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_GOOGLE_PROFILE_MANAGER_REASONING_EFFORT', 'low'),
                    /*
                     * Optional indicative pricing for the shadow metrics. When
                     * unset the report states that the router does not meter a
                     * cost, and only the measured token counts are reported.
                     */
                    'input_price_per_1m' => env('GREPLIO_AI_MANAGER_GOOGLE_PROFILE_MANAGER_INPUT_PRICE_PER_1M'),
                    'output_price_per_1m' => env('GREPLIO_AI_MANAGER_GOOGLE_PROFILE_MANAGER_OUTPUT_PRICE_PER_1M'),
                ],
                'customer_recovery_playbook' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_CUSTOMER_RECOVERY_PLAYBOOK_MAX_OUTPUT_TOKENS', 4000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_CUSTOMER_RECOVERY_PLAYBOOK_REASONING_EFFORT', 'low'),
                ],
                /*
                 * Step 29A — Content Ideas: a small, structured set of content
                 * opportunities for one location. Provider/model are inherited
                 * from the AI manager (DEV: deepseek / deepseek-v4-pro).
                 */
                'content_opportunity' => [
                    /*
                     * Step 46 — DeepSeek reasoning tokens count inside
                     * output_tokens and the live pilot observed ~5.4k reasoning
                     * tokens before the visible JSON, so 6000 truncated the
                     * answer (provider incomplete / max_output_tokens). 12000
                     * matches the other reasoning-heavy manager tasks.
                     */
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_CONTENT_OPPORTUNITY_MAX_OUTPUT_TOKENS', 12000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_CONTENT_OPPORTUNITY_REASONING_EFFORT', 'low'),
                ],
                /*
                 * Step 31A — Local Visibility Analyst (shadow vNext). Short
                 * structured output: a headline, at most three measured facts,
                 * one explanation and one next step. The budget only has to
                 * cover reasoning tokens plus a small JSON body.
                 */
                'local_visibility_intelligence' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_LOCAL_VISIBILITY_MAX_OUTPUT_TOKENS', 4000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_LOCAL_VISIBILITY_REASONING_EFFORT', 'low'),
                ],
                /*
                 * Step 31C — the Local Visibility Action Manager decides one
                 * customer-value action (or none). Same model as the rest of
                 * the manager stack (DEV: deepseek-v4-pro), never hardcoded.
                 */
                'local_visibility_action_manager' => [
                    /*
                     * DeepSeek reasoning tokens count inside output_tokens: the
                     * action contract (decision + evidence + experiment +
                     * verification plan) needs the same headroom as the other
                     * reasoning tasks, otherwise the model returns an empty
                     * visible answer.
                     */
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_LOCAL_VISIBILITY_ACTION_MAX_OUTPUT_TOKENS', 12000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_LOCAL_VISIBILITY_ACTION_REASONING_EFFORT', 'low'),
                    /*
                     * Optional indicative pricing for the shadow report. When
                     * unset the report states that the router does not meter a
                     * cost and only reports the measured token counts.
                     */
                    'input_price_per_1m' => env('GREPLIO_AI_MANAGER_LOCAL_VISIBILITY_ACTION_INPUT_PRICE_PER_1M'),
                    'output_price_per_1m' => env('GREPLIO_AI_MANAGER_LOCAL_VISIBILITY_ACTION_OUTPUT_PRICE_PER_1M'),
                ],
                /*
                 * Step 32C — Review Growth Manager (shadow). DEV runs DeepSeek;
                 * production changes providers in configuration only.
                 */
                /*
                 * Step 40A.2C — dedicated Review Ask Training task. Small,
                 * schema-constrained JSON; low reasoning so the model stays on
                 * the review-asking objective.
                 */
                'review_ask_training' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_ASK_TRAINING_MAX_OUTPUT_TOKENS', 4000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_REVIEW_ASK_TRAINING_REASONING_EFFORT', 'low'),
                ],
                'review_growth_manager' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_REVIEW_GROWTH_MAX_OUTPUT_TOKENS', 10000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_REVIEW_GROWTH_REASONING_EFFORT', 'low'),
                    'input_price_per_1m' => env('GREPLIO_AI_MANAGER_REVIEW_GROWTH_INPUT_PRICE_PER_1M'),
                    'output_price_per_1m' => env('GREPLIO_AI_MANAGER_REVIEW_GROWTH_OUTPUT_PRICE_PER_1M'),
                ],
                /*
                 * Step 33A — Report Executive Intelligence (shadow). The model
                 * only summarizes/prioritizes the deterministic truth packet.
                 */
                'report_executive_intelligence' => [
                    'max_output_tokens' => env('GREPLIO_AI_MANAGER_REPORT_EXECUTIVE_MAX_OUTPUT_TOKENS', 6000),
                    'reasoning_effort' => env('GREPLIO_AI_MANAGER_REPORT_EXECUTIVE_REASONING_EFFORT', 'low'),
                    'input_price_per_1m' => env('GREPLIO_AI_MANAGER_REPORT_EXECUTIVE_INPUT_PRICE_PER_1M'),
                    'output_price_per_1m' => env('GREPLIO_AI_MANAGER_REPORT_EXECUTIVE_OUTPUT_PRICE_PER_1M'),
                ],
                /*
                 * Greplio corporate marketing (platform-owned). Provider/model
                 * stay configurable via services.greplio.marketing.text.*; only
                 * the output budgets live here. DeepSeek counts reasoning
                 * tokens inside output_tokens, so the budgets are generous
                 * enough that visible JSON is always produced.
                 */
                'marketing_social' => [
                    'max_output_tokens' => env('GREPLIO_MARKETING_SOCIAL_MAX_OUTPUT_TOKENS', 6000),
                    'reasoning_effort' => env('GREPLIO_MARKETING_SOCIAL_REASONING_EFFORT', 'low'),
                ],
                'marketing_blog' => [
                    'max_output_tokens' => env('GREPLIO_MARKETING_BLOG_MAX_OUTPUT_TOKENS', 12000),
                    'reasoning_effort' => env('GREPLIO_MARKETING_BLOG_REASONING_EFFORT', 'low'),
                ],
                'marketing_rewrite' => [
                    'max_output_tokens' => env('GREPLIO_MARKETING_REWRITE_MAX_OUTPUT_TOKENS', 3000),
                    'reasoning_effort' => env('GREPLIO_MARKETING_REWRITE_REASONING_EFFORT', 'low'),
                ],
                'marketing_topic_generation' => [
                    'max_output_tokens' => env('GREPLIO_MARKETING_TOPIC_MAX_OUTPUT_TOKENS', 3000),
                    'reasoning_effort' => env('GREPLIO_MARKETING_TOPIC_REASONING_EFFORT', 'low'),
                ],
                'marketing_claim_validation' => [
                    'max_output_tokens' => env('GREPLIO_MARKETING_CLAIM_VALIDATION_MAX_OUTPUT_TOKENS', 3000),
                    'reasoning_effort' => env('GREPLIO_MARKETING_CLAIM_VALIDATION_REASONING_EFFORT', 'low'),
                ],
            ],
            'providers' => [
                'deepseek' => [
                    'api_key' => env('DEEPSEEK_API_KEY'),
                    'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
                    'protocol' => env('DEEPSEEK_PROTOCOL', 'responses'),
                    'model' => env('DEEPSEEK_MODEL', 'deepseek-v4-flash'),
                    /*
                     * Provider runtime settings. The defaults preserve the
                     * historical adapter behaviour (60s request timeout, 5s
                     * connect timeout, 1 initial attempt + 1 transport retry),
                     * but reasoning models can need a longer request timeout,
                     * so they are environment-driven per provider instead of
                     * being hardcoded in application code.
                     */
                    'timeout' => max(1, (int) env('DEEPSEEK_TIMEOUT', 60)),
                    'connect_timeout' => max(1, (int) env('DEEPSEEK_CONNECT_TIMEOUT', 5)),
                    'max_attempts' => max(1, (int) env('DEEPSEEK_MAX_ATTEMPTS', 2)),
                    /*
                     * Rate-limit handling. The bounded reply-quality loop makes
                     * many calls, so provider throttling (HTTP 429) is retried
                     * with backoff honouring Retry-After, bounded by
                     * max_attempts. Configurable, never hardcoded.
                     */
                    'retry_on_rate_limit' => (bool) env('DEEPSEEK_RETRY_ON_RATE_LIMIT', true),
                    'rate_limit_delay_ms' => max(0, (int) env('DEEPSEEK_RATE_LIMIT_DELAY_MS', 2000)),
                ],
                'openai' => [
                    'api_key' => env('GREPLIO_OPENAI_API_KEY', env('OPENAI_API_KEY')),
                    'base_url' => env('GREPLIO_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
                    'protocol' => 'responses',
                    'model' => env(
                        'GREPLIO_AI_MANAGER_OPENAI_MODEL',
                        env('GREPLIO_GOOGLE_POST_TEXT_MODEL', env('GREPLIO_OPENAI_MODEL', 'gpt-4.1-mini')),
                    ),
                ],
            ],
        ],
        /*
         * Step 20B — optional Mobile App (self-hosted ntfy) channel.
         *
         * One Greplio-operated ntfy server; one private authenticated topic
         * per Greplio user. OFF until explicitly enabled in DEV
         * configuration. The publisher token is a server-side secret stored
         * in environment only (never in the database, queue, browser or
         * review artifacts).
         */
        /*
         * Step 26A — Customer Recovery & Review Policy Playbook research.
         *
         * Refresh is periodic and explicitly gated: the runtime engine reads
         * the stored, structured playbook and never browses. Sources are an
         * explicit allow-list (official Google help/policy plus selected
         * customer-experience / service-recovery research), so a refresh can
         * never turn into an open crawl. Raw research content is digested into
         * structured guidance and discarded.
         */
        /*
         * Step 26B — customer-facing Customer Issues.
         *
         * `enabled` is the rollback switch: turning it off hides the Customer
         * Issues surface and brings the legacy Risk Alerts navigation back,
         * without deleting or rewriting any analysis, issue row or legacy alert.
         */
        'customer_issues' => [
            'enabled' => env('GREPLIO_CUSTOMER_ISSUES_ENABLED', true),
        ],
        'customer_recovery' => [
            'playbook_refresh_enabled' => env('GREPLIO_CUSTOMER_RECOVERY_PLAYBOOK_REFRESH_ENABLED', false),
            'playbook_refresh_days' => (int) env('GREPLIO_CUSTOMER_RECOVERY_PLAYBOOK_REFRESH_DAYS', 30),
            'research' => [
                'fetch_timeout' => (int) env('GREPLIO_CUSTOMER_RECOVERY_RESEARCH_TIMEOUT', 20),
                'max_excerpt_chars' => (int) env('GREPLIO_CUSTOMER_RECOVERY_RESEARCH_MAX_EXCERPT_CHARS', 3000),
                /*
                 * DeepSeek Responses API has no native web search. External
                 * discovery reuses Greplio's existing DataForSEO Google organic
                 * SERP client; it stays OFF unless explicitly enabled because
                 * the curated allow-list is sufficient.
                 */
                'serp_enabled' => env('GREPLIO_CUSTOMER_RECOVERY_RESEARCH_SERP_ENABLED', false),
                'serp_location' => env('GREPLIO_CUSTOMER_RECOVERY_RESEARCH_SERP_LOCATION', 'United States'),
                'serp_poll_attempts' => (int) env('GREPLIO_CUSTOMER_RECOVERY_RESEARCH_SERP_POLL_ATTEMPTS', 6),
                'serp_poll_delay_ms' => (int) env('GREPLIO_CUSTOMER_RECOVERY_RESEARCH_SERP_POLL_DELAY_MS', 5000),
                'serp_queries' => [
                    'service recovery best practices customer complaints',
                    'how to respond to negative customer reviews best practice',
                ],
                'sources' => [
                    [
                        'title' => 'Google Business Profile: reply to reviews',
                        'url' => 'https://support.google.com/business/answer/3474050',
                        'source_type' => 'official_google_help',
                    ],
                    [
                        'title' => 'Google prohibited and restricted content policy',
                        'url' => 'https://support.google.com/contributionpolicy/answer/7400114',
                        'source_type' => 'official_google_policy',
                    ],
                    [
                        'title' => 'HubSpot: service recovery',
                        'url' => 'https://blog.hubspot.com/service/service-recovery',
                        'source_type' => 'customer_experience_research',
                    ],
                    [
                        'title' => 'ReviewTrackers: responding to negative reviews',
                        'url' => 'https://www.reviewtrackers.com/blog/respond-negative-reviews/',
                        'source_type' => 'reputation_management_research',
                    ],
                    [
                        'title' => 'Qualtrics XM: customer experience research',
                        'url' => 'https://www.qualtrics.com/experience-management/customer/',
                        'source_type' => 'customer_experience_research',
                    ],
                ],
            ],
        ],
        /*
         * Greplio corporate marketing (platform-owned, NOT tenant data).
         *
         * This system promotes Greplio itself from the super-admin panel. It
         * deliberately reuses the shared GreplioAiRouter providers
         * (services.greplio.ai_manager.providers.*) for text and the existing
         * OpenAI image configuration for imagery; only the marketing task
         * budgets, cadence and safety ceilings live here.
         */
        'marketing' => [
            'timezone' => (string) env('GREPLIO_MARKETING_TIMEZONE', config('app.timezone', 'UTC')),
            'text' => [
                // Blank = inherit the shared AI manager provider.
                'provider' => env('GREPLIO_MARKETING_TEXT_PROVIDER'),
                // Blank = inherit the selected provider's configured model.
                'model' => env('GREPLIO_MARKETING_TEXT_MODEL'),
                // Blank = no fallback (a configured provider failure fails visibly).
                'fallback_provider' => env('GREPLIO_MARKETING_TEXT_FALLBACK_PROVIDER'),
                'fallback_model' => env('GREPLIO_MARKETING_TEXT_FALLBACK_MODEL'),
            ],
            'image' => [
                'provider' => (string) env('GREPLIO_MARKETING_IMAGE_PROVIDER', 'openai'),
                // Blank = reuse services.greplio.google_post_image_model.
                'model' => env('GREPLIO_MARKETING_IMAGE_MODEL'),
                'size' => (string) env('GREPLIO_MARKETING_IMAGE_SIZE', '1024x1024'),
                'quality' => (string) env('GREPLIO_MARKETING_IMAGE_QUALITY', 'medium'),
                'output_format' => (string) env('GREPLIO_MARKETING_IMAGE_OUTPUT_FORMAT', 'png'),
            ],
            /*
             * Daily safety ceilings. These are guard rails, not the intended
             * cadence: the marketing planner never generates more than the
             * automation frequency allows.
             */
            'daily_limits' => [
                'social' => max(0, (int) env('GREPLIO_MARKETING_DAILY_SOCIAL_LIMIT', 5)),
                'blog' => max(0, (int) env('GREPLIO_MARKETING_DAILY_BLOG_LIMIT', 2)),
                'image' => max(0, (int) env('GREPLIO_MARKETING_DAILY_IMAGE_LIMIT', 10)),
            ],
            /*
             * Anti-repetition window: the generator is shown the most recent
             * hooks/topics and a deterministic normalized similarity check
             * rejects near-duplicates before autonomous publishing.
             */
            'recent_social_posts' => max(1, (int) env('GREPLIO_MARKETING_RECENT_SOCIAL_POSTS', 20)),
            'recent_blog_titles' => max(1, (int) env('GREPLIO_MARKETING_RECENT_BLOG_TITLES', 10)),
            'duplicate_similarity_threshold' => (float) env('GREPLIO_MARKETING_DUPLICATE_SIMILARITY_THRESHOLD', 0.7),
            'utm' => [
                'medium' => (string) env('GREPLIO_MARKETING_UTM_MEDIUM', 'social'),
                'campaign' => (string) env('GREPLIO_MARKETING_UTM_CAMPAIGN', 'greplio-marketing'),
            ],
        ],
        'ntfy' => [
            'enabled' => (bool) env('GREPLIO_NTFY_ENABLED', false),
            'base_url' => (string) env('GREPLIO_NTFY_BASE_URL', ''),
            'display_base_url' => (string) env('GREPLIO_NTFY_DISPLAY_BASE_URL', ''),
            'binary' => (string) env('GREPLIO_NTFY_BINARY', '/usr/local/bin/ntfy'),
            'config_file' => (string) env('GREPLIO_NTFY_CONFIG_FILE', '/etc/ntfy/server.yml'),
            'publisher_username' => (string) env('GREPLIO_NTFY_PUBLISHER_USERNAME', 'greplio-publisher'),
            'publisher_token' => (string) env('GREPLIO_NTFY_PUBLISHER_TOKEN', ''),
            'http_timeout_seconds' => (float) env('GREPLIO_NTFY_HTTP_TIMEOUT_SECONDS', 10),
            'http_connect_timeout_seconds' => (float) env('GREPLIO_NTFY_HTTP_CONNECT_TIMEOUT_SECONDS', 5),
            'health_timeout_seconds' => (float) env('GREPLIO_NTFY_HEALTH_TIMEOUT_SECONDS', 3),
            'health_ttl_seconds' => max(5, (int) env('GREPLIO_NTFY_HEALTH_TTL_SECONDS', 60)),
            'cli_timeout_seconds' => (float) env('GREPLIO_NTFY_CLI_TIMEOUT_SECONDS', 30),
            'retry_seconds' => (int) env('GREPLIO_NTFY_RETRY_SECONDS', 60),
            'max_test_per_hour' => max(1, (int) env('GREPLIO_NTFY_MAX_TEST_PER_HOUR', 5)),
            'message_cache_duration' => (string) env('GREPLIO_NTFY_MESSAGE_CACHE_DURATION', '12h'),
            'upstream_base_url' => (string) env('GREPLIO_NTFY_UPSTREAM_BASE_URL', ''),
            'topic_prefix' => 'greplio-',
        ],
    ],

];
