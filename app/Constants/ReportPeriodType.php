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
