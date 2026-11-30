<?php

namespace App\Constants;

/**
 * Location-scoped access for a user inside a tenant.
 *
 * Tenant owners/admins keep full tenant access; managers and viewers are
 * limited to the locations explicitly assigned to them.
 */
enum LocationAccessLevel: string
{
    case MANAGER = 'manager';
    case VIEWER = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::MANAGER => __('Location manager'),
            self::VIEWER => __('Location viewer'),
        };
    }
}
