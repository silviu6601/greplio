<?php

namespace App\Constants;

/**
 * Agency staff roles (Step 16A). Small bounded role model.
 */
class AgencyRole
{
    public const AGENCY_OWNER = 'agency_owner';

    public const AGENCY_MANAGER = 'agency_manager';

    public const AGENCY_ANALYST = 'agency_analyst';

    public const ALL = [
        self::AGENCY_OWNER,
        self::AGENCY_MANAGER,
        self::AGENCY_ANALYST,
    ];
}
