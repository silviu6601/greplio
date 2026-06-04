<?php

namespace App\Constants;

class ReviewSyncFrequency
{
    public const DAILY = 'daily';

    public const TWICE_DAILY = 'twice_daily';

    public const WEEKLY = 'weekly';

    public const FREQUENCIES = [
        self::DAILY,
        self::TWICE_DAILY,
        self::WEEKLY,
    ];
}
