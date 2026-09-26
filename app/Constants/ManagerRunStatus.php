<?php

namespace App\Constants;

class ManagerRunStatus
{
    public const RUNNING = 'RUNNING';

    public const COMPLETED = 'COMPLETED';

    public const COMPLETED_WITH_WARNINGS = 'COMPLETED_WITH_WARNINGS';

    public const FAILED = 'FAILED';

    public const FINISHED = [
        self::COMPLETED,
        self::COMPLETED_WITH_WARNINGS,
        self::FAILED,
    ];
}
