<?php

namespace App\Constants;

class GreplioAlertSeverity
{
    public const INFO = 'info';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    public const SEVERITIES = [
        self::INFO,
        self::WARNING,
        self::CRITICAL,
    ];

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::SEVERITIES)
            ->mapWithKeys(fn (string $severity): array => [$severity => __(str($severity)->headline()->toString())])
            ->all();
    }
}
