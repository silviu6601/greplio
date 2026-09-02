<?php

namespace App\Services\Greplio\Notifications;

/**
 * Step 20A mobile addition — deterministic platform/context state for Web
 * Push UX. Customer-facing copy maps from these states; no internal keys are
 * shown to customers directly.
 */
class GreplioWebPushPlatformService
{
    public const DESKTOP_SUPPORTED = 'desktop_supported';

    public const ANDROID_SUPPORTED = 'android_supported';

    public const IOS_HOME_SCREEN_REQUIRED = 'ios_home_screen_required';

    public const IOS_HOME_SCREEN_SUPPORTED = 'ios_home_screen_supported';

    public const PERMISSION_REQUIRED = 'permission_required';

    public const PERMISSION_DENIED = 'permission_denied';

    public const SUBSCRIBED = 'subscribed';

    public const UNSUPPORTED = 'unsupported_browser';

    /**
     * @param  array<string, mixed>  $context
     */
    public function state(array $context): string
    {
        $browser = strtolower((string) ($context['browser'] ?? ''));
        $platform = strtolower((string) ($context['platform'] ?? ''));
        $standalone = (bool) ($context['standalone'] ?? false);
        $permission = (string) ($context['permission'] ?? 'default');
        $subscribed = (bool) ($context['subscribed'] ?? false);
        $capable = (bool) ($context['capable'] ?? true);

        if (! $capable) {
            return self::UNSUPPORTED;
        }
        if ($subscribed) {
            return self::SUBSCRIBED;
        }
        $isIos = in_array($platform, ['ios', 'ipados'], true) || str_contains($browser, 'safari') && str_contains($platform, 'iphone');
        if ($isIos && ! $standalone) {
            return self::IOS_HOME_SCREEN_REQUIRED;
        }
        if ($isIos && $standalone) {
            return self::IOS_HOME_SCREEN_SUPPORTED;
        }
        if ($platform === 'android' || in_array($browser, ['chrome', 'firefox', 'edge'], true) || str_contains($browser, 'mobile')) {
            return str_contains($platform, 'android') ? self::ANDROID_SUPPORTED : self::DESKTOP_SUPPORTED;
        }
        if ($permission === 'denied') {
            return self::PERMISSION_DENIED;
        }
        if ($permission === 'granted') {
            return self::PERMISSION_REQUIRED;
        }

        return self::DESKTOP_SUPPORTED;
    }
}
