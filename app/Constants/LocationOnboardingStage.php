<?php

namespace App\Constants;

class LocationOnboardingStage
{
    public const LOCATION_CREATED = 'location_created';

    public const READ_PROFILE_DISCOVERED = 'read_profile_discovered';

    public const READ_SYNC_STARTED = 'read_sync_started';

    public const GOOGLE_CONNECTION_REQUIRED = 'google_connection_required';

    public const GOOGLE_CONNECTED = 'google_connected';

    public const GBP_DESTINATION_MAPPING_REQUIRED = 'gbp_destination_mapping_required';

    public const GBP_DESTINATION_VERIFIED = 'gbp_destination_verified';

    public const INITIAL_SYNC_RUNNING = 'initial_sync_running';

    public const READY = 'ready';

    public const ORDERED = [
        self::LOCATION_CREATED,
        self::READ_PROFILE_DISCOVERED,
        self::READ_SYNC_STARTED,
        self::GOOGLE_CONNECTION_REQUIRED,
        self::GOOGLE_CONNECTED,
        self::GBP_DESTINATION_MAPPING_REQUIRED,
        self::GBP_DESTINATION_VERIFIED,
        self::INITIAL_SYNC_RUNNING,
        self::READY,
    ];
}
