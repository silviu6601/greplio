<?php

namespace App\Constants;

class BundleReviewImportStatus
{
    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const RATE_LIMITED = 'rate_limited';

    public const TERMINAL = [
        self::COMPLETED,
        self::FAILED,
        self::RATE_LIMITED,
    ];
}
