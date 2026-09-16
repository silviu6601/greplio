<?php

namespace App\Constants;

/**
 * Step 26A — the order of operations the manager should follow.
 */
class CustomerIssueReplyTiming
{
    public const REPLY_NOW = 'REPLY_NOW';

    public const CHECK_THEN_REPLY = 'CHECK_THEN_REPLY';

    public const RESOLVE_PRIVATELY_FIRST = 'RESOLVE_PRIVATELY_FIRST';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::REPLY_NOW, self::CHECK_THEN_REPLY, self::RESOLVE_PRIVATELY_FIRST];
    }

    public static function label(string $timing): string
    {
        return match ($timing) {
            self::REPLY_NOW => __('Reply now'),
            self::CHECK_THEN_REPLY => __('Check first, then reply'),
            default => __('Resolve privately first'),
        };
    }

    public static function normalize(?string $timing): string
    {
        $candidate = strtoupper(trim((string) $timing));
        $candidate = str_replace([' ', '-'], '_', $candidate);

        return in_array($candidate, self::all(), true) ? $candidate : self::REPLY_NOW;
    }
}
