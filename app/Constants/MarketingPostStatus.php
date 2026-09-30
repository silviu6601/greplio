<?php

namespace App\Constants;

/**
 * Local lifecycle of a Greplio corporate marketing post.
 *
 * This is Greplio's intent; bundle.social owns remote execution. Local states
 * are mapped from, but never flatten, the remote lifecycle.
 */
enum MarketingPostStatus: string
{
    case DRAFT = 'draft';
    case READY = 'ready';
    case SCHEDULED = 'scheduled';
    case PUBLISHING = 'publishing';
    case PUBLISHED = 'published';
    case NEEDS_ATTENTION = 'needs_attention';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::READY => 'Ready',
            self::SCHEDULED => 'Scheduled',
            self::PUBLISHING => 'Publishing',
            self::PUBLISHED => 'Published',
            self::NEEDS_ATTENTION => 'Needs attention',
            self::FAILED => 'Failed',
            self::CANCELLED => 'Cancelled',
        };
    }

    /**
     * Statuses that occupy a future social slot (used by the automation
     * planner to prevent duplicate autonomous posts).
     *
     * @return array<int, string>
     */
    public static function occupyingFutureSlot(): array
    {
        return [
            self::READY->value,
            self::SCHEDULED->value,
            self::PUBLISHING->value,
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::PUBLISHED, self::FAILED, self::CANCELLED], true);
    }
}
