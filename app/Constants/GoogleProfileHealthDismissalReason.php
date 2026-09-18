<?php

namespace App\Constants;

/**
 * Step 28B.1 — the short, optional dismissal reason. No long form.
 */
class GoogleProfileHealthDismissalReason
{
    public const NOT_APPLICABLE = 'not_applicable';

    public const ALREADY_HANDLED = 'already_handled_elsewhere';

    public const BUSINESS_CHOICE = 'business_choice';

    public const OTHER = 'other';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::NOT_APPLICABLE => __('Not applicable'),
            self::ALREADY_HANDLED => __('Already handled elsewhere'),
            self::BUSINESS_CHOICE => __('Business choice'),
            self::OTHER => __('Other'),
        ];
    }

    public static function label(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        return self::options()[$reason] ?? $reason;
    }
}
