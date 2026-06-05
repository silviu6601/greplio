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

    'greplio' => [
        'ai_reply_provider' => env('GREPLIO_AI_REPLY_PROVIDER', 'local'),
        'ai_reply_model' => env('GREPLIO_AI_REPLY_MODEL'),
        'reply_draft_provider' => env('GREPLIO_REPLY_DRAFT_PROVIDER', 'rule_based'),
        'openai_api_key' => env('GREPLIO_OPENAI_API_KEY', env('OPENAI_API_KEY')),
        'openai_reply_model' => env('GREPLIO_OPENAI_REPLY_MODEL', env('GREPLIO_AI_REPLY_MODEL')),
        'openai_base_url' => env('GREPLIO_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'ai_reply_drafts_enabled' => env('GREPLIO_AI_REPLY_DRAFTS_ENABLED', false),
        'ai_reply_prompt_version' => env('GREPLIO_AI_REPLY_PROMPT_VERSION', 'v1'),
        'ai_reply_max_length' => env('GREPLIO_AI_REPLY_MAX_LENGTH', 900),
        'store_provider_raw_payloads' => env('GREPLIO_STORE_PROVIDER_RAW_PAYLOADS', true),
        'provider_raw_payload_retention_days' => env('GREPLIO_PROVIDER_RAW_PAYLOAD_RETENTION_DAYS', 180),
        'show_raw_provider_payloads' => env('GREPLIO_SHOW_RAW_PROVIDER_PAYLOADS', false),
    ],

];
