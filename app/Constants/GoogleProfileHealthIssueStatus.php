<?php

namespace App\Constants;

/**
 * Step 28B.1 — the small Profile Health issue workflow.
 *
 * Priority (FIX_FIRST / IMPROVE / KEEP_FRESH) stays on the issue itself: the
 * tabs answer "what am I working on", the priority answers "how important is
 * this".
 */
class GoogleProfileHealthIssueStatus
{
    public const NEEDS_ACTION = 'needs_action';

    public const RESOLVED = 'resolved';

    public const DISMISSED = 'dismissed';

    /**
     * How a resolved issue became resolved: claimed by the user, or verified
     * from the current Google profile facts.
     */
    public const RESOLUTION_USER = 'user';

    public const RESOLUTION_VERIFIED = 'verified';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::NEEDS_ACTION, self::RESOLVED, self::DISMISSED];
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::RESOLVED => __('Resolved'),
            self::DISMISSED => __('Dismissed'),
            default => __('Needs action'),
        };
    }

    public static function tone(string $status): string
    {
        return match ($status) {
            self::RESOLVED => 'success',
            self::DISMISSED => 'gray',
            default => 'warning',
        };
    }
}
