<?php

namespace App\Constants;

class GreplioGoLiveState
{
    public const NOT_STARTED = 'not_started';

    public const ACTIVATION_QUEUED = 'activation_queued';

    public const ACTIVATING = 'activating';

    public const LIVE = 'live';

    public const LIVE_WITH_EXCEPTIONS = 'live_with_exceptions';

    public const BLOCKED = 'blocked';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::NOT_STARTED => __('Not started'),
            self::ACTIVATION_QUEUED => __('Activation queued'),
            self::ACTIVATING => __('Activating'),
            self::LIVE => __('Live'),
            self::LIVE_WITH_EXCEPTIONS => __('Live with exceptions'),
            self::BLOCKED => __('Blocked'),
        ];
    }
}
