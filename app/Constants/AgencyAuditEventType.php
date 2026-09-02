<?php

namespace App\Constants;

class AgencyAuditEventType
{
    public const AGENCY_CREATED = 'agency_created';

    public const AGENCY_CLIENT_LINKED = 'agency_client_linked';

    public const AGENCY_CLIENT_UNLINKED = 'agency_client_unlinked';

    public const TEMPLATE_APPLIED = 'template_applied';

    public const BRANDING_CHANGED = 'branding_changed';

    public const REPORT_GENERATED = 'report_generated';
}
