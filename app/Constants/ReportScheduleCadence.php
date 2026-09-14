<?php

namespace App\Constants;

/**
 * Step 24H.4.1 — customer-facing automatic report cadence.
 *
 * Cadence maps to the canonical report artifact: daily -> daily report,
 * weekly -> weekly report, monthly -> monthly report, custom (selected
 * weekdays) -> the weekly report for that week.
 */
class ReportScheduleCadence
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const CUSTOM = 'custom';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::DAILY => __('Daily'),
            self::WEEKLY => __('Weekly'),
            self::MONTHLY => __('Monthly'),
            self::CUSTOM => __('Selected weekdays'),
        ];
    }

    /**
     * Canonical report period type produced by each cadence.
     */
    public static function reportPeriodType(string $cadence): string
    {
        return match ($cadence) {
            self::DAILY => ReportPeriodType::DAILY,
            self::MONTHLY => ReportPeriodType::MONTHLY,
            default => ReportPeriodType::WEEKLY,
        };
    }
}
