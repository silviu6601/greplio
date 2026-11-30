<?php

namespace App\Constants;

enum GoogleConnectionStatus: string
{
    case NOT_CONNECTED = 'not_connected';
    case CONNECTING = 'connecting';
    case CONNECTED = 'connected';
    case ERROR = 'error';
}
