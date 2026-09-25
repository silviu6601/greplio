<?php

namespace App\Constants;

/**
 * Step 41 — workspace activation states.
 *
 * This is the customer-facing activation vocabulary for a workspace that has
 * not reached first value yet. Every state is derived from persisted product
 * truth; the raw values are internal and are never rendered in the UI.
 */
class GreplioActivationState
{
    public const NO_LOCATIONS = 'no_locations';

    public const LOCATIONS_NEED_MONITORING = 'locations_need_monitoring';

    public const SYNCING = 'syncing';

    public const READY_FOR_FIRST_VALUE = 'ready_for_first_value';

    public const ACTIVE = 'active';

    /** @var array<int, string> */
    public const ORDER = [
        self::NO_LOCATIONS,
        self::LOCATIONS_NEED_MONITORING,
        self::SYNCING,
        self::READY_FOR_FIRST_VALUE,
        self::ACTIVE,
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::NO_LOCATIONS => __('Add your locations'),
            self::LOCATIONS_NEED_MONITORING => __('Start monitoring'),
            self::SYNCING => __('Greplio is checking your locations'),
            self::READY_FOR_FIRST_VALUE => __('Your first actions are ready'),
            self::ACTIVE => __("You're up and running"),
        ];
    }

    public static function label(string $state): string
    {
        return self::labels()[$state] ?? __(ucfirst(str_replace('_', ' ', $state)));
    }

    public static function isActive(string $state): bool
    {
        return $state === self::ACTIVE;
    }
}
