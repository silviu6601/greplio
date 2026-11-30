<?php

namespace App\Constants;

enum LocationOnboardingStatus: string
{
    case STARTED = 'started';
    case CONNECTING = 'connecting';
    case READY = 'ready';
    case ERROR = 'error';

    public function label(): string
    {
        return match ($this) {
            self::STARTED => __('Ready to connect'),
            self::CONNECTING => __('Connection in progress'),
            self::READY => __('Choose your Google location'),
            self::ERROR => __('Connection needs attention'),
        };
    }
}
