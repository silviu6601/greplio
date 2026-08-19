<?php

namespace App\Constants;

final class ReviewReplyAutomationMode
{
    public const MANUAL_ONLY = 'manual_only';

    public const AUTO_SAFE_ONLY = 'auto_safe_only';

    public const APPROVAL_REQUIRED = 'approval_required';

    public const OPTIONS = [
        self::MANUAL_ONLY => 'Manual only',
        self::AUTO_SAFE_ONLY => 'Automatic safe replies',
        self::APPROVAL_REQUIRED => 'Approval required',
    ];
}
