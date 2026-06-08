<?php

namespace App\Constants;

class ReviewReportStatus
{
    public const NOT_REPORTED = 'not_reported';

    public const REPORTED_MANUALLY = 'reported_manually';

    public const REJECTED_BY_GOOGLE = 'rejected_by_google';

    public const APPEALED = 'appealed';

    public const REMOVED = 'removed';

    public const NO_ACTION = 'no_action';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::NOT_REPORTED => __('Not reported'),
            self::REPORTED_MANUALLY => __('Reported manually'),
            self::REJECTED_BY_GOOGLE => __('Rejected by Google'),
            self::APPEALED => __('Appealed'),
            self::REMOVED => __('Removed'),
            self::NO_ACTION => __('No action'),
        ];
    }
}
