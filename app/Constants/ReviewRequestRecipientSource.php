<?php

namespace App\Constants;

class ReviewRequestRecipientSource
{
    public const MANUAL = 'manual';

    public const CSV = 'csv';

    public const IMPORT = 'import';

    public const DEMO = 'demo';

    public const API = 'api';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::MANUAL => __('Manual'),
            self::CSV => __('CSV'),
            self::IMPORT => __('Import'),
            self::DEMO => __('Demo'),
            self::API => __('API'),
        ];
    }
}
