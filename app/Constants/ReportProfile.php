<?php

namespace App\Constants;

/**
 * Bounded reporting presentation profiles (Step 16A). Presentation over
 * canonical data; no separate business logic.
 */
class ReportProfile
{
    public const EXECUTIVE = 'executive';

    public const OPERATIONS = 'operations';

    public const REPUTATION_GROWTH = 'reputation_growth';

    public const ALL = [
        self::EXECUTIVE,
        self::OPERATIONS,
        self::REPUTATION_GROWTH,
    ];
}
