<?php

namespace App\Services\Greplio\Notifications;

use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;

/**
 * Step 20A.3 — canonical shared client/business Twilio connection.
 *
 * Reuses ReviewRequestSendingSetting (tenant-scoped encrypted client Twilio
 * credentials). One connection per client is shared by review-request SMS and
 * Greplio team notification SMS when client-owned credentials exist.
 * Platform/env Twilio is NEVER used for team notifications.
 */
class ClientTwilioConnectionService
{
    /**
     * @return array<string, mixed>
     */
    public function resolveForTenant(Tenant $tenant): array
    {
        $setting = ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->first();
        $clientOwned = $setting !== null
            && (bool) $setting->use_tenant_twilio_credentials
            && filled($setting->twilio_account_sid_encrypted)
            && filled($setting->twilio_auth_token_encrypted)
            && (filled($setting->twilio_from_number) || filled($setting->sms_from_number));

        if (! $clientOwned) {
            return [
                'available' => false,
                'client_owned' => false,
                'status' => 'not_configured',
                'reason' => 'client_twilio_not_configured',
            ];
        }

        return [
            'available' => true,
            'client_owned' => true,
            'status' => 'connected',
            'reason' => 'shared_client_connection',
            'setting_id' => (int) $setting->id,
            'sid' => (string) decrypt($setting->twilio_account_sid_encrypted),
            'token' => (string) decrypt($setting->twilio_auth_token_encrypted),
            'from' => filled($setting->twilio_from_number) ? (string) $setting->twilio_from_number : (string) $setting->sms_from_number,
        ];
    }
}
