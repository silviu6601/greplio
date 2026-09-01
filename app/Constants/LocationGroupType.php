<?php

namespace App\Constants;

class LocationGroupType
{
    public const REGION = 'region';

    public const DISTRICT = 'district';

    public const BRAND = 'brand';

    public const DIVISION = 'division';

    public const ALL = [
        self::REGION,
        self::DISTRICT,
        self::BRAND,
        self::DIVISION,
    ];
}
