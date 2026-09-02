<?php

use App\Constants\GreplioCapability;

/*
 * Step 18A — Greplio commercial capability catalog.
 *
 * Billing/catalog configuration only. Pricing and Lemon Squeezy variant ids
 * live in the existing SaaSykit catalog (products/plans); this file maps a
 * canonical plan key (product slug) to capabilities and capacity limits.
 *
 * null capacity = unlimited. No magic 999999 numbers.
 *
 * The DEV unlock flag (GREPLIO_COMMERCIAL_UNLOCK_ALL, default false) lets a
 * documented DEV environment exercise every capability without inventing a
 * paid subscription; production semantics are identical and default locked.
 */
return [
    'dev_unlock_all' => (bool) env('GREPLIO_COMMERCIAL_UNLOCK_ALL', false),

    'default_plan_key' => null,

    /*
     * Every product tier can use these base capabilities.
     */
    'base_capabilities' => [
        GreplioCapability::CORE_REVIEWS,
        GreplioCapability::REVIEW_REPLY_AI,
        GreplioCapability::PROFILE_HEALTH,
        GreplioCapability::GOOGLE_POSTS,
        GreplioCapability::HQ_INTELLIGENCE,
        GreplioCapability::MONTHLY_REPORTS,
    ],

    /*
     * Internal plan key -> capability bundle. Keys match the configured
     * Greplio product slugs (SaaSykit Product.slug). Unknown products fall
     * back to an empty bundle (no premium feature, capacity governed by the
     * existing location billing defaults).
     */
    'bundles' => [
        'greplio-starter' => [
            'capabilities' => [],
            'limits' => [
                'max_locations' => 5,
            ],
        ],
        'greplio-growth' => [
            'capabilities' => [
                GreplioCapability::REVIEW_GROWTH,
                GreplioCapability::CUSTOMER_DATA_INGESTION,
                GreplioCapability::OPERATIONS_MANAGER,
                GreplioCapability::OUTCOME_INTELLIGENCE,
                GreplioCapability::PORTFOLIO_AUTOPILOT,
            ],
            'limits' => [
                'max_locations' => 15,
            ],
        ],
        'greplio-scale' => [
            'capabilities' => [
                GreplioCapability::REVIEW_GROWTH,
                GreplioCapability::CUSTOMER_DATA_INGESTION,
                GreplioCapability::OPERATIONS_MANAGER,
                GreplioCapability::LOCAL_VISIBILITY,
                GreplioCapability::COMPETITIVE_GROWTH,
                GreplioCapability::MULTI_SOURCE_REPUTATION,
                GreplioCapability::PORTFOLIO_AUTOPILOT,
                GreplioCapability::AUTONOMY,
                GreplioCapability::OUTCOME_INTELLIGENCE,
                GreplioCapability::LOCATION_GROUPS,
            ],
            'limits' => [
                'max_locations' => 30,
            ],
        ],
        'greplio-agency' => [
            'capabilities' => [
                GreplioCapability::AGENCY_COMMAND_CENTER,
                GreplioCapability::WHITE_LABEL_REPORTS,
                GreplioCapability::MONTHLY_REPORTS,
            ],
            'limits' => [],
        ],
    ],

    /*
     * Agency account defaults when no agency billing product is configured.
     * V1: agency consolidated billing is deferred; capacity/white-label are
     * configuration + AgencyAccount.metadata (explicit, not a paid claim).
     */
    'agency' => [
        'default_client_capacity' => (int) env('GREPLIO_AGENCY_DEFAULT_CLIENT_CAPACITY', 100),
        'default_staff_capacity' => env('GREPLIO_AGENCY_DEFAULT_STAFF_CAPACITY') !== null
            ? (int) env('GREPLIO_AGENCY_DEFAULT_STAFF_CAPACITY')
            : null,
        // Step 16A agency branding was on by default before commercial
        // entitlements existed; entitlement removal is simulated explicitly
        // via AgencyAccount.metadata.white_label = false or a future agency
        // billing product. No paid status is implied by this default.
        'default_white_label' => (bool) env('GREPLIO_AGENCY_DEFAULT_WHITE_LABEL', true),
    ],
];
