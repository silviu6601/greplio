<?php

namespace App\Constants;

class ReviewRequestRecipientStatus
{
    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const OPTED_OUT = 'opted_out';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::PENDING => __('Pending'),
            self::SENT => __('Sent'),
            self::SKIPPED => __('Skipped'),
            self::FAILED => __('Failed'),
            self::OPTED_OUT => __('Opted Out'),
        ];
    }
}
