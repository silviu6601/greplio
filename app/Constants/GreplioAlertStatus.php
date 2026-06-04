<?php

namespace App\Constants;

class GreplioAlertStatus
{
    public const PENDING = 'pending';

    public const ACKNOWLEDGED = 'acknowledged';

    public const RESOLVED = 'resolved';

    public const DISMISSED = 'dismissed';

    public const STATUSES = [
        self::PENDING,
        self::ACKNOWLEDGED,
        self::RESOLVED,
        self::DISMISSED,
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
