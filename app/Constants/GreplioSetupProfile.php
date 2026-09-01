<?php

namespace App\Constants;

/**
 * Activation profiles (Step 12A). AUTOPILOT only PROPOSES policies; external
 * auto-execution still requires explicit confirmation (Step 10A).
 */
class GreplioSetupProfile
{
    public const ESSENTIAL = 'essential';

    public const MANAGED = 'managed';

    public const AUTOPILOT = 'autopilot';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ESSENTIAL => __('Essential — reviews, alerts, profile monitoring'),
            self::MANAGED => __('Managed — Essential + Content, Review Growth, Visibility, Business Issues'),
            self::AUTOPILOT => __('Controlled autopilot — Managed + selected safe external actions within limits'),
        ];
    }
}
