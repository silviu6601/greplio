<?php

namespace App\Constants;

class AlertNotificationDeliveryStatus
{
    public const PENDING = 'pending';

    public const SKIPPED = 'skipped';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const STATUSES = [
        self::PENDING,
        self::SKIPPED,
        self::SENT,
        self::FAILED,
    ];

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::STATUSES)
            ->mapWithKeys(fn (string $status): array => [$status => __(str($status)->headline()->toString())])
            ->all();
    }
}
