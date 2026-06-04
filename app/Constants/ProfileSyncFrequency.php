<?php

namespace App\Constants;

class ProfileSyncFrequency
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const FREQUENCIES = [
        self::DAILY,
        self::WEEKLY,
    ];
}
