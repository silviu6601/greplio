<?php

namespace App\Constants;

class CustomerVisitEventStatus
{
    public const ACCEPTED = 'accepted';

    public const DUPLICATE = 'duplicate';

    public const INVALID = 'invalid';

    public const UNRESOLVED_LOCATION = 'unresolved_location';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ACCEPTED => __('Accepted'),
            self::DUPLICATE => __('Duplicate'),
            self::INVALID => __('Invalid'),
            self::UNRESOLVED_LOCATION => __('Unresolved location'),
        ];
    }
}
