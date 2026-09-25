<?php

namespace App\Constants;

/**
 * Step 20A.1 — canonical Greplio staff notification contract.
 *
 * Delivery/presentation semantics only. Domain systems keep authority for
 * what happened and severity. WEB_PUSH/SMS channels were added in sub-epics
 * 20A.2/20A.3; the ntfy Mobile App channel is Step 20B.
 */
class GreplioNotification
{
    // Categories (customer-facing families).
    public const CATEGORY_REPUTATION_RISK = 'reputation_risk';

    public const CATEGORY_HUMAN_APPROVAL = 'human_approval_required';

    public const CATEGORY_OPERATIONS = 'operations';

    public const CATEGORY_REPORTS = 'reports';

    public const CATEGORY_CONNECTION_SETUP = 'connection_or_setup';

    public const CATEGORY_SYSTEM_ACCOUNT = 'system_or_account';

    /**
     * Step 40A — the smallest canonical category for review-growth work
     * (internal review reminders for staff). It inherits every existing tenant
     * default, member override, channel preference and quiet-hours rule.
     */
    public const CATEGORY_REVIEW_GROWTH = 'review_growth';

    public const CATEGORIES = [
        self::CATEGORY_REPUTATION_RISK,
        self::CATEGORY_HUMAN_APPROVAL,
        self::CATEGORY_OPERATIONS,
        self::CATEGORY_REPORTS,
        self::CATEGORY_CONNECTION_SETUP,
        self::CATEGORY_SYSTEM_ACCOUNT,
        self::CATEGORY_REVIEW_GROWTH,
    ];

    // Severity (delivery policy only).
    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_IMPORTANT = 'important';

    public const SEVERITY_NORMAL = 'normal';

    public const SEVERITY_INFORMATIONAL = 'informational';

    // Channels.
    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WEB_PUSH = 'web_push';

    public const CHANNEL_NTFY = 'ntfy';

    public const CHANNEL_SMS = 'sms';

    // Delivery states mapped onto existing AlertNotificationDeliveryStatus
    // where possible (pending=queued, sent=accepted, skipped, failed).
    public const STATE_QUEUED = 'pending';

    public const STATE_SENDING = 'sending';

    public const STATE_ACCEPTED = 'sent';

    public const STATE_SKIPPED = 'skipped';

    public const STATE_FAILED = 'failed';

    // Failure categories.
    public const FAILURE_CHANNEL_DISABLED = 'channel_disabled';

    public const FAILURE_NO_DESTINATION = 'no_destination';

    public const FAILURE_RECIPIENT_NOT_AUTHORIZED = 'recipient_not_authorized';

    public const FAILURE_INVALID_DESTINATION = 'invalid_destination';

    public const FAILURE_TRANSPORT_REJECTED = 'transport_rejected';

    public const FAILURE_RATE_LIMITED = 'rate_limited';

    public const FAILURE_TEMPORARY = 'temporary_failure';

    public const FAILURE_PERMANENT = 'permanent_failure';

    // Step 20B ntfy-specific bounded classifications (plain-language in UI).
    public const FAILURE_MOBILE_NOT_CONNECTED = 'mobile_app_not_connected';

    public const FAILURE_NTFY_UNAVAILABLE = 'ntfy_unavailable';

    public const FAILURE_NTFY_AUTH = 'ntfy_auth_failure';

    public const FAILURE_NTFY_TOPIC_ACCESS = 'ntfy_topic_access_error';

    // Recipient kinds supported by the v1 resolver.
    public const RECIPIENT_EXPLICIT = 'explicit_user';

    public const RECIPIENT_OPERATIONS_OWNER = 'operations_owner';

    public const RECIPIENT_TENANT_ADMIN = 'tenant_admin';
}
