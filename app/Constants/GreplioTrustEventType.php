<?php

namespace App\Constants;

/**
 * Trust Record lifecycle event types (Step 10A).
 *
 * Append-only facts; stages are never rewritten into each other.
 */
class GreplioTrustEventType
{
    public const OBSERVED = 'observed';

    public const DECIDED = 'decided';

    public const PREPARED = 'prepared';

    public const HUMAN_APPROVED = 'human_approved';

    public const POLICY_AUTHORIZED = 'policy_authorized';

    public const EXECUTION_STARTED = 'execution_started';

    public const EXECUTED = 'executed';

    public const VERIFIED = 'verified';

    public const OUTCOME_OBSERVED = 'outcome_observed';

    public const FAILED = 'failed';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const PAUSED = 'paused';

    public const LIMIT_DEFERRED = 'limit_deferred';

    public const POLICY_CHANGED = 'policy_changed';

    public const CORRECTION = 'correction';

    public const ASSIGNED = 'assigned';

    public const STARTED = 'started';

    public const OVERDUE = 'overdue';

    public const ESCALATED = 'escalated';

    public const COMPLETED = 'completed';

    public const MONITORING = 'monitoring';

    public const REOPENED = 'reopened';

    public const RESOLVED = 'resolved';

    public const SIGNAL_IMPROVING = 'signal_improving';

    public const SIGNAL_WORSENING = 'signal_worsening';

    public const SIGNAL_NOT_RECURRING = 'signal_not_recurring';

    public const LOCATION_ADDED = 'location_added';

    public const INTEGRATION_CONFIGURED = 'integration_configured';

    public const ACTIVATION_STARTED = 'activation_started';

    public const ACTIVATION_COMPLETED = 'activation_completed';

    public const ACTIVATION_FAILED = 'activation_failed';

    public const SOURCE_CONNECTED = 'source_connected';

    public const SOURCE_CONNECTION_FAILED = 'source_connection_failed';

    public const MULTI_SOURCE_ISSUE_OBSERVED = 'multi_source_issue_observed';

    public const PLAN_ENTITLEMENTS_CHANGED = 'plan_entitlements_changed';

    public const CAPACITY_EXCEEDED = 'capacity_exceeded';

    public const PREMIUM_EXECUTION_BLOCKED = 'premium_execution_blocked';

    public const AGENCY_CLIENT_CAPACITY_CHANGED = 'agency_client_capacity_changed';

    public const SUSTAINED_IMPROVEMENT_OBSERVED = 'sustained_improvement_observed';

    public const ISSUE_RELAPSED = 'issue_relapsed';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::OBSERVED => __('Observed'),
            self::DECIDED => __('Decided'),
            self::PREPARED => __('Prepared'),
            self::HUMAN_APPROVED => __('Approved'),
            self::POLICY_AUTHORIZED => __('Policy authorized'),
            self::EXECUTION_STARTED => __('Execution started'),
            self::EXECUTED => __('Executed'),
            self::VERIFIED => __('Verified'),
            self::OUTCOME_OBSERVED => __('Outcome observed'),
            self::FAILED => __('Failed'),
            self::REJECTED => __('Rejected'),
            self::CANCELLED => __('Cancelled'),
            self::PAUSED => __('Paused'),
            self::LIMIT_DEFERRED => __('Limit deferred'),
            self::POLICY_CHANGED => __('Policy changed'),
            self::CORRECTION => __('Correction'),
            self::ASSIGNED => __('Assigned'),
            self::STARTED => __('Started'),
            self::OVERDUE => __('Overdue'),
            self::ESCALATED => __('Escalated'),
            self::COMPLETED => __('Completed'),
            self::MONITORING => __('Monitoring'),
            self::REOPENED => __('Reopened'),
            self::RESOLVED => __('Resolved'),
            self::SIGNAL_IMPROVING => __('Signal improving'),
            self::SIGNAL_WORSENING => __('Signal worsening'),
            self::SIGNAL_NOT_RECURRING => __('Signal not recurring'),
            self::LOCATION_ADDED => __('Location added'),
            self::INTEGRATION_CONFIGURED => __('Integration configured'),
            self::ACTIVATION_STARTED => __('Activation started'),
            self::ACTIVATION_COMPLETED => __('Activation completed'),
            self::ACTIVATION_FAILED => __('Activation failed'),
            self::SOURCE_CONNECTED => __('Source connected'),
            self::SOURCE_CONNECTION_FAILED => __('Source connection failed'),
            self::MULTI_SOURCE_ISSUE_OBSERVED => __('Multi-source issue observed'),
            self::PLAN_ENTITLEMENTS_CHANGED => __('Plan entitlements changed'),
            self::CAPACITY_EXCEEDED => __('Capacity exceeded'),
            self::PREMIUM_EXECUTION_BLOCKED => __('Premium execution blocked'),
            self::AGENCY_CLIENT_CAPACITY_CHANGED => __('Agency client capacity changed'),
        ];
    }
}
