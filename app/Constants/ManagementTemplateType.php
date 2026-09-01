<?php

namespace App\Constants;

class ManagementTemplateType
{
    public const AUTONOMY = 'autonomy';

    public const REVIEW_GROWTH = 'review_growth';

    public const OPERATIONS = 'operations';

    public const REPORTING = 'reporting';

    public const BRANDING = 'branding';

    public const ALL = [
        self::AUTONOMY,
        self::REVIEW_GROWTH,
        self::OPERATIONS,
        self::REPORTING,
        self::BRANDING,
    ];
}
