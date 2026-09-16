<?php

namespace App\Constants;

/**
 * Step 26A — how urgently a manager should act on a customer issue.
 *
 * This is deliberately about the BUSINESS response, not compliance severity:
 * ACT_NOW means the issue is live and keeps costing customers today.
 */
class CustomerIssuePriority
{
    public const ACT_NOW = 'ACT_NOW';

    public const NEEDS_ATTENTION = 'NEEDS_ATTENTION';

    public const MONITOR = 'MONITOR';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::ACT_NOW, self::NEEDS_ATTENTION, self::MONITOR];
    }

    public static function label(string $priority): string
    {
        return match ($priority) {
            self::ACT_NOW => __('Act now'),
            self::NEEDS_ATTENTION => __('Needs attention'),
            default => __('Monitor'),
        };
    }

    public static function normalize(?string $priority): string
    {
        $candidate = strtoupper(trim((string) $priority));
        $candidate = str_replace([' ', '-'], '_', $candidate);

        return in_array($candidate, self::all(), true) ? $candidate : self::MONITOR;
    }
}
