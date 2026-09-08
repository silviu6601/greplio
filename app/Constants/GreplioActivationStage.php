<?php

namespace App\Constants;

/**
 * Step 21A — customer activation journey stages.
 *
 * The journey is DERIVED from persisted product state; these labels are the
 * only staging vocabulary shared by the service, widgets and tests.
 */
class GreplioActivationStage
{
    public const ACCOUNT_READY = 'account_ready';

    public const BUSINESS_CREATED = 'business_created';

    public const GOOGLE_CONNECTION_PENDING = 'google_connection_pending';

    public const GOOGLE_CONNECTED = 'google_connected';

    public const INITIAL_SYNC_RUNNING = 'initial_sync_running';

    public const INITIAL_SYNC_COMPLETE = 'initial_sync_complete';

    public const REAL_FINDINGS_AVAILABLE = 'real_findings_available';

    public const FIRST_ACTION_PREPARED = 'first_action_prepared';

    public const READY_TO_GO_LIVE = 'ready_to_go_live';

    public const LIVE = 'live';

    public const DEMO_EXPLORATION = 'demo_exploration';

    /**
     * Ordered customer journey. Demo exploration is not part of the real
     * journey and is never marked "complete" for a real tenant.
     *
     * @var array<int, string>
     */
    public const JOURNEY_ORDER = [
        self::ACCOUNT_READY,
        self::BUSINESS_CREATED,
        self::GOOGLE_CONNECTION_PENDING,
        self::GOOGLE_CONNECTED,
        self::INITIAL_SYNC_RUNNING,
        self::INITIAL_SYNC_COMPLETE,
        self::REAL_FINDINGS_AVAILABLE,
        self::FIRST_ACTION_PREPARED,
        self::READY_TO_GO_LIVE,
        self::LIVE,
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::ACCOUNT_READY => __('Account ready'),
            self::BUSINESS_CREATED => __('Business created'),
            self::GOOGLE_CONNECTION_PENDING => __('Connect Google'),
            self::GOOGLE_CONNECTED => __('Google connected'),
            self::INITIAL_SYNC_RUNNING => __('Syncing your profile'),
            self::INITIAL_SYNC_COMPLETE => __('Initial sync complete'),
            self::REAL_FINDINGS_AVAILABLE => __('Real findings available'),
            self::FIRST_ACTION_PREPARED => __('First action prepared'),
            self::READY_TO_GO_LIVE => __('Ready to go live'),
            self::LIVE => __('Live'),
            self::DEMO_EXPLORATION => __('Sample business (Demo)'),
        ];
    }

    public static function label(string $stage): string
    {
        return self::labels()[$stage] ?? __(ucfirst(str_replace('_', ' ', $stage)));
    }
}
