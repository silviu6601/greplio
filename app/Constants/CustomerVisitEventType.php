<?php

namespace App\Constants;

/**
 * Bounded set of customer/visit event types Greplio accepts for review growth.
 *
 * Only COMPLETED interaction types may become review-request eligible.
 * Draft/cancelled/no-show statuses are rejected by the ingestion validator.
 */
class CustomerVisitEventType
{
    public const VISIT_COMPLETED = 'visit_completed';

    public const APPOINTMENT_COMPLETED = 'appointment_completed';

    public const SERVICE_COMPLETED = 'service_completed';

    public const PURCHASE_COMPLETED = 'purchase_completed';

    public const STAY_COMPLETED = 'stay_completed';

    public const MANUAL_CUSTOMER_EVENT = 'manual_customer_event';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::VISIT_COMPLETED => __('Visit completed'),
            self::APPOINTMENT_COMPLETED => __('Appointment completed'),
            self::SERVICE_COMPLETED => __('Service completed'),
            self::PURCHASE_COMPLETED => __('Purchase completed'),
            self::STAY_COMPLETED => __('Stay completed'),
            self::MANUAL_CUSTOMER_EVENT => __('Manual customer event'),
        ];
    }
}
