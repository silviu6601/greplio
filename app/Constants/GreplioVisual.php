<?php

namespace App\Constants;

/**
 * Step 20C — bounded visual/content-image policy vocabulary.
 *
 * Customer-safe labels are mapped at the UI boundary; these constants never
 * leak raw enum names into customer pages.
 */
class GreplioVisual
{
    // Media categories (bounded, customer-safe).
    public const MEDIA_GENERAL = 'general';

    public const MEDIA_LOGO = 'logo';

    public const MEDIA_TEAM = 'team';

    public const MEDIA_PREMISES = 'premises';

    public const MEDIA_SERVICE = 'service';

    public const MEDIA_PRODUCT = 'product';

    public const MEDIA_LIFESTYLE = 'lifestyle';

    public const MEDIA_PROMOTION = 'promotion';

    public const MEDIA_EVENT = 'event';

    public const MEDIA_OTHER = 'other';

    public const COLLECTION_BUSINESS_IMAGES = 'business_images';

    public const COLLECTION_BUSINESS_LOGO = 'business_logo';

    public const COLLECTION_LOCATION_IMAGES = 'location_images';

    public const MEDIA_CATEGORIES = [
        self::MEDIA_GENERAL,
        self::MEDIA_LOGO,
        self::MEDIA_TEAM,
        self::MEDIA_PREMISES,
        self::MEDIA_SERVICE,
        self::MEDIA_PRODUCT,
        self::MEDIA_LIFESTYLE,
        self::MEDIA_PROMOTION,
        self::MEDIA_EVENT,
        self::MEDIA_OTHER,
    ];

    // Provenance (factual origin, stored on media custom properties).
    public const PROVENANCE_CUSTOMER_UPLOAD = 'CUSTOMER_UPLOAD';

    public const PROVENANCE_AI_GENERATED = 'AI_GENERATED';

    public const PROVENANCE_LEGACY_GENERATED = 'LEGACY_GENERATED';

    public const PROVENANCE_EXTERNAL_SOURCE = 'EXTERNAL_SOURCE';

    // People policy for AI images.
    public const PEOPLE_NATURAL_LIFESTYLE = 'natural_lifestyle';

    public const PEOPLE_ADULTS = 'adults';

    public const PEOPLE_FAMILIES = 'families';

    public const PEOPLE_AVOID = 'avoid_people';

    // AI image policy (customer-facing simplified in UI).
    public const AI_POLICY_AI_ALLOWED = 'ai_allowed';

    public const AI_POLICY_REAL_MEDIA_PREFERRED = 'real_media_preferred';

    public const AI_POLICY_NO_AI = 'no_ai';

    public const AI_POLICY_NO_IMAGES = 'no_images';

    // Visual archetypes (deterministic concept selection; never shown raw to
    // customers).
    public const ARCHETYPE_HUMAN_LIFESTYLE = 'HUMAN_LIFESTYLE';

    public const ARCHETYPE_HUMAN_PORTRAIT = 'HUMAN_PORTRAIT';

    public const ARCHETYPE_FAMILY_LIFESTYLE = 'FAMILY_LIFESTYLE';

    public const ARCHETYPE_GENERAL_WELLNESS = 'GENERAL_WELLNESS';

    public const ARCHETYPE_PRODUCT_SERVICE_DETAIL = 'PRODUCT_OR_SERVICE_DETAIL';

    public const ARCHETYPE_ABSTRACT_CONCEPT = 'ABSTRACT_CONCEPT';

    public const ARCHETYPE_SEASONAL_LIFESTYLE = 'SEASONAL_LIFESTYLE';

    public const ARCHETYPE_REAL_MEDIA_REQUIRED = 'REAL_MEDIA_REQUIRED';

    // Location visual strength (subtle by default; explicit only for
    // community/local-event topics).
    public const LOCATION_VISUAL_STRENGTH_NONE = 'NONE';

    public const LOCATION_VISUAL_STRENGTH_SUBTLE = 'SUBTLE';

    public const LOCATION_VISUAL_STRENGTH_EXPLICIT = 'EXPLICIT';

    public const SPECIFICITY_LEVEL_POST = 1;

    public const SPECIFICITY_LEVEL_INDUSTRY = 2;

    public const SPECIFICITY_LEVEL_BUSINESS_LOCATION_MOOD = 3;

    public const SPECIFICITY_LEVEL_REAL_ASSET = 4;
}
