<?php

namespace App\Services\Greplio\Notifications;

use App\Constants\GreplioNotification;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Step 20A.4 — canonical notification policy matrix + quiet hours.
 *
 * Deterministic defaults per category/severity; user preference rows override
 * matrix defaults; SMS is OFF unless explicitly enabled; quiet hours are
 * evaluated in the tenant/user timezone (fallback UTC).
 */
class GreplioNotificationPolicyService
{
    public const QUIET_START_HOUR = 22;

    public const QUIET_END_HOUR = 8;

    /**
     * Category => [email, web_push, sms] default (web push, SMS and mobile
     * app are preferences, not matrix defaults; values matter only when the
     * user explicitly enables them).
     */
    public const DEFAULTS = [
        GreplioNotification::CATEGORY_REPUTATION_RISK => ['email' => true, 'web_push' => false, 'sms' => false],
        GreplioNotification::CATEGORY_HUMAN_APPROVAL => ['email' => true, 'web_push' => false, 'sms' => false],
        GreplioNotification::CATEGORY_OPERATIONS => ['email' => true, 'web_push' => false, 'sms' => false],
        GreplioNotification::CATEGORY_REPORTS => ['email' => true, 'web_push' => false, 'sms' => false],
        GreplioNotification::CATEGORY_CONNECTION_SETUP => ['email' => true, 'web_push' => false, 'sms' => false],
        GreplioNotification::CATEGORY_SYSTEM_ACCOUNT => ['email' => true, 'web_push' => false, 'sms' => false],
        GreplioNotification::CATEGORY_REVIEW_GROWTH => ['email' => true, 'web_push' => true, 'sms' => false],
    ];

    public function emailDefault(string $category): bool
    {
        return (bool) (self::DEFAULTS[$category]['email'] ?? true);
    }

    public function pushDefault(string $category): bool
    {
        return (bool) (self::DEFAULTS[$category]['web_push'] ?? false);
    }

    public function smsDefault(): bool
    {
        return false;
    }

    /**
     * Category defaults applied at explicit mobile-app setup time. Reports
     * and system/account stay OFF; the user can enable them per category.
     */
    public function ntfySetupDefault(string $category): bool
    {
        return in_array($category, [
            GreplioNotification::CATEGORY_REPUTATION_RISK,
            GreplioNotification::CATEGORY_HUMAN_APPROVAL,
            GreplioNotification::CATEGORY_OPERATIONS,
            GreplioNotification::CATEGORY_CONNECTION_SETUP,
            GreplioNotification::CATEGORY_REVIEW_GROWTH,
        ], true);
    }

    public function timezone(Tenant $tenant, ?User $user): string
    {
        if ($user !== null && filled($user->timezone)) {
            return (string) $user->timezone;
        }
        if (filled($tenant->timezone)) {
            return (string) $tenant->timezone;
        }

        return 'UTC';
    }

    /**
     * @return array{allowed:bool, reason:string, next_window_at:?string}
     */
    public function quietHours(Tenant $tenant, ?User $user, string $severity, Carbon $now): array
    {
        $tz = $this->timezone($tenant, $user);
        $local = $now->copy()->setTimezone($tz);
        $hour = (int) $local->format('G');
        $inQuiet = $hour >= self::QUIET_START_HOUR || $hour < self::QUIET_END_HOUR;
        if (! $inQuiet) {
            return ['allowed' => true, 'reason' => 'outside_quiet_hours', 'next_window_at' => null];
        }
        if ($severity === GreplioNotification::SEVERITY_CRITICAL) {
            return ['allowed' => true, 'reason' => 'critical_bypass', 'next_window_at' => null];
        }

        $next = $now->copy()->setTimezone($tz)->setTime(self::QUIET_END_HOUR, 0);
        if ($next->lte($now)) {
            $next->addDay();
        }

        return ['allowed' => false, 'reason' => 'quiet_hours', 'next_window_at' => $next->toDateTimeString()];
    }
}
