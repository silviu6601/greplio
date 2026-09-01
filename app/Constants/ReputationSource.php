<?php

namespace App\Constants;

/**
 * Canonical external reputation sources (Step 14A).
 *
 * A SOURCE is where customers leave feedback (e.g., Google). An ADAPTER is
 * the provider that serves it (e.g., DataForSEO serves Google reviews).
 */
class ReputationSource
{
    public const GOOGLE = 'google';

    public const YELP = 'yelp';

    public const FAKE = 'fake';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::GOOGLE => __('Google'),
            self::YELP => __('Yelp'),
            self::FAKE => __('Sandbox'),
        ];
    }
}
