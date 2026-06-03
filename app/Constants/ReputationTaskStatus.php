<?php

namespace App\Constants;

class ReputationTaskStatus
{
    public const OPEN = 'open';

    public const IN_PROGRESS = 'in_progress';

    public const COMPLETED = 'completed';

    public const OVERDUE = 'overdue';

    public const SKIPPED = 'skipped';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::OPEN => __('Open'),
            self::IN_PROGRESS => __('In Progress'),
            self::COMPLETED => __('Completed'),
            self::OVERDUE => __('Overdue'),
            self::SKIPPED => __('Skipped'),
        ];
    }
}
