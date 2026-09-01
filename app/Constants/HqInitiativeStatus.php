<?php

namespace App\Constants;

class HqInitiativeStatus
{
    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ACTIVE => __('Active'),
            self::COMPLETED => __('Completed'),
            self::CANCELLED => __('Cancelled'),
        ];
    }
}
