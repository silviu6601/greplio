<?php

namespace App\Constants;

class LocationConnectionState
{
    public const CONNECTED = 'connected';

    public const NEEDS_GOOGLE_CONNECTION = 'needs_google_connection';

    public const NEEDS_LOCATION_MAPPING = 'needs_location_mapping';

    public const NEEDS_RECONNECT = 'needs_reconnect';

    public const READ_ONLY = 'read_only';

    public const NEEDS_ATTENTION = 'needs_attention';

    public const STATES = [
        self::CONNECTED,
        self::NEEDS_GOOGLE_CONNECTION,
        self::NEEDS_LOCATION_MAPPING,
        self::NEEDS_RECONNECT,
        self::READ_ONLY,
        self::NEEDS_ATTENTION,
    ];
}
