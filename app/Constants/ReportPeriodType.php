<?php

namespace App\Constants;

class ReportPeriodType
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const CUSTOM = 'custom';

    /**
     * Step 22A — persisted customer-success summaries. These are canonical
     * weekly_reports rows rendered on the customer "Your summary" surface;
     * they intentionally stay out of the generic report-type options so they
     * are never offered as ad-hoc report periods.
     */
    public const CUSTOMER_WEEKLY = 'customer_weekly';

    public const FIRST_MONTH = 'first_month';

    /**
     * Step 23A — canonical executive monthly value review + renewal proof.
     * One persisted review per tenant/month/scope, rendered on the customer
     * "Monthly review" surface and derived from the same weekly_reports table.
     */
    public const MONTHLY_VALUE_REVIEW = 'monthly_value_review';

    /**
     * Step 43 — the Executive Business Review. One persisted row per tenant +
     * closed period (previous calendar month, or previous Monday–Sunday week),
     * rendered on the Reports surfaces and kept immutable as historical
     * evidence once generated.
     */
    public const EXECUTIVE_REVIEW = 'executive_business_review';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::DAILY => __('Daily'),
            self::WEEKLY => __('Weekly'),
            self::MONTHLY => __('Monthly'),
            self::CUSTOM => __('Custom'),
        ];
    }
}
