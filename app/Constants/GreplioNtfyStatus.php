<?php

namespace App\Constants;

/**
 * Step 20B — internal lifecycle states for a Greplio Mobile App (ntfy)
 * subscription mapping. Customer UI maps these to plain-language statuses and
 * never exposes the raw value.
 */
class GreplioNtfyStatus
{
    public const ACTIVE = 'active';

    public const NEEDS_RECONNECT = 'needs_reconnect';

    public const REVOKED = 'revoked';

    public const STATUSES = [
        self::ACTIVE,
        self::NEEDS_RECONNECT,
        self::REVOKED,
    ];
}
