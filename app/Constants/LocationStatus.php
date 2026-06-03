<?php

namespace App\Constants;

class LocationStatus
{
    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const ARCHIVED = 'archived';

    public const STATUSES = [
        self::ACTIVE,
        self::INACTIVE,
        self::ARCHIVED,
    ];
}
