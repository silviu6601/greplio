<?php

namespace App\Constants;

/**
 * Deterministic review-growth customer source state per location.
 *
 * CONNECTED: an active ingestion connection can map events to this location,
 * but no events have been ingested yet. ACTIVE: events are flowing within the
 * configured staleness window. STALE: the connection exists but no events
 * arrived within the window. ERROR: the connection is revoked or its latest
 * ingestion run recorded failures. NOT_CONFIGURED: no active connection maps
 * to this location.
 */
class CustomerDataSourceHealth
{
    public const CONNECTED = 'connected';

    public const ACTIVE = 'active';

    public const STALE = 'stale';

    public const ERROR = 'error';

    public const NOT_CONFIGURED = 'not_configured';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::CONNECTED => __('Connected'),
            self::ACTIVE => __('Active'),
            self::STALE => __('Stale'),
            self::ERROR => __('Error'),
            self::NOT_CONFIGURED => __('Not configured'),
        ];
    }
}
