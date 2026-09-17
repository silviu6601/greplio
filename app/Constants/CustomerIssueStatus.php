<?php

namespace App\Constants;

/**
 * Step 26B — the small customer-facing Customer Issues workflow.
 *
 * Priority ("Act now / Needs attention / Monitor") stays inside the issue and
 * is never mixed into this list: the tabs answer "what am I working on", the
 * priority answers "how urgent is the issue itself".
 */
class CustomerIssueStatus
{
    public const NEEDS_ATTENTION = 'needs_attention';

    public const WATCHING = 'watching';

    public const RESOLVED = 'resolved';

    /**
     * Explicitly set aside by a human. Dismissed issues leave every workflow
     * tab (including "All issues") without deleting the review or the analysis.
     */
    public const DISMISSED = 'dismissed';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::NEEDS_ATTENTION, self::WATCHING, self::RESOLVED, self::DISMISSED];
    }

    /**
     * @return array<int, string>
     */
    public static function open(): array
    {
        return [self::NEEDS_ATTENTION, self::WATCHING];
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::NEEDS_ATTENTION => __('Needs attention'),
            self::WATCHING => __('Watching'),
            self::RESOLVED => __('Resolved'),
            self::DISMISSED => __('Dismissed'),
            default => __('Needs attention'),
        };
    }

    /**
     * The default workflow status derived from the persisted intelligence.
     * A manager decision (resolved/dismissed) always wins over this.
     */
    public static function defaultForPriority(string $priority): string
    {
        return in_array($priority, [CustomerIssuePriority::ACT_NOW, CustomerIssuePriority::NEEDS_ATTENTION], true)
            ? self::NEEDS_ATTENTION
            : self::WATCHING;
    }
}
