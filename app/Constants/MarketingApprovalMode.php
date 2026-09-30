<?php

namespace App\Constants;

enum MarketingApprovalMode: string
{
    case DRAFT_FOR_REVIEW = 'draft_for_review';
    case AUTO_PUBLISH = 'auto_publish';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT_FOR_REVIEW => 'Draft for review',
            self::AUTO_PUBLISH => 'Auto schedule/publish',
        };
    }
}
