<?php

namespace App\Constants;

class ReviewRequestCampaignStatus
{
    public const DRAFT = 'draft';

    public const READY = 'ready';

    public const SCHEDULED = 'scheduled';

    public const SENDING = 'sending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::DRAFT => __('Draft'),
            self::READY => __('Ready'),
            self::SCHEDULED => __('Scheduled'),
            self::SENDING => __('Sending'),
            self::COMPLETED => __('Completed'),
            self::FAILED => __('Failed'),
            self::CANCELLED => __('Cancelled'),
        ];
    }
}
