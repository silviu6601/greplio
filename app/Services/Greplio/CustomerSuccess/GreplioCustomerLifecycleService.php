<?php

namespace App\Services\Greplio\CustomerSuccess;

use App\Constants\GreplioCustomerSuccessWindow;
use App\Constants\GreplioTrustEventType;
use App\Models\GreplioTrustRecord;
use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * Step 22A — canonical first-30-day lifecycle age.
 *
 * The age is always derived from persisted factual truth (tenants.go_live_at
 * first, then activation_completed_at, then the earliest persisted
 * ACTIVATION_COMPLETED trust record). It never uses logins, page visits,
 * sessions, or browser state, and it never fabricates progress.
 */
class GreplioCustomerLifecycleService
{
    public const SOURCE_GO_LIVE_AT = 'go_live_at';

    public const SOURCE_ACTIVATION_COMPLETED_AT = 'activation_completed_at';

    public const SOURCE_TRUST_RECORD = 'trust_record';

    /**
     * @return array{at: ?CarbonImmutable, source: ?string}
     */
    public function wentLiveAt(Tenant $tenant): array
    {
        if ($tenant->go_live_at !== null) {
            return [
                'at' => CarbonImmutable::instance($tenant->go_live_at),
                'source' => self::SOURCE_GO_LIVE_AT,
            ];
        }

        if ($tenant->activation_completed_at !== null) {
            return [
                'at' => CarbonImmutable::instance($tenant->activation_completed_at),
                'source' => self::SOURCE_ACTIVATION_COMPLETED_AT,
            ];
        }

        $record = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::ACTIVATION_COMPLETED)
            ->orderBy('occurred_at')
            ->first();

        if ($record?->occurred_at !== null) {
            return [
                'at' => CarbonImmutable::instance($record->occurred_at),
                'source' => self::SOURCE_TRUST_RECORD,
            ];
        }

        return ['at' => null, 'source' => null];
    }

    /**
     * @return array{available: bool, window: ?string, window_label: ?string, age_days: ?int, went_live_at: ?string, source: ?string}
     */
    public function stateFor(Tenant $tenant, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $wentLive = $this->wentLiveAt($tenant);

        if ($wentLive['at'] === null) {
            return [
                'available' => false,
                'window' => null,
                'window_label' => null,
                'age_days' => null,
                'went_live_at' => null,
                'source' => null,
            ];
        }

        $ageDays = max(0, (int) $wentLive['at']->startOfDay()->diffInDays($now->startOfDay()));
        $window = GreplioCustomerSuccessWindow::forAgeDays($ageDays);

        return [
            'available' => true,
            'window' => $window,
            'window_label' => GreplioCustomerSuccessWindow::label($window),
            'age_days' => $ageDays,
            'went_live_at' => $wentLive['at']->toDateTimeString(),
            'source' => $wentLive['source'],
        ];
    }
}
