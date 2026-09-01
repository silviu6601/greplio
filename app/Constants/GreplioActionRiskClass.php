<?php

namespace App\Constants;

/**
 * Deterministic Greplio product policy risk classes (Step 10A).
 *
 * These are product policy classes, NOT legal or security certifications.
 */
class GreplioActionRiskClass
{
    public const SAFE_INTERNAL = 'safe_internal';

    public const LOW_RISK_EXTERNAL = 'low_risk_external';

    public const PUBLIC_CONTENT = 'public_content';

    public const SENSITIVE_PUBLIC_RESPONSE = 'sensitive_public_response';

    public const PROFILE_MUTATION = 'profile_mutation';

    public const DESTRUCTIVE_UNSUPPORTED = 'destructive_unsupported';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::SAFE_INTERNAL => __('Safe internal'),
            self::LOW_RISK_EXTERNAL => __('Low risk external'),
            self::PUBLIC_CONTENT => __('Public content'),
            self::SENSITIVE_PUBLIC_RESPONSE => __('Sensitive public response'),
            self::PROFILE_MUTATION => __('Profile mutation'),
            self::DESTRUCTIVE_UNSUPPORTED => __('Destructive / unsupported'),
        ];
    }
}
