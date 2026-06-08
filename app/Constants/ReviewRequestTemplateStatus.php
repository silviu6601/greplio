<?php

namespace App\Constants;

class ReviewRequestTemplateStatus
{
    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ACTIVE => __('Active'),
            self::INACTIVE => __('Inactive'),
        ];
    }
}
