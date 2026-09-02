<?php

namespace App\Services\Greplio\Notifications;

use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Step 20A.3 — team/staff notification SMS through the client's shared Twilio.
 *
 * Never falls back to platform/env Twilio. Identifier-only jobs re-resolve the
 * current client connection before send.
 */
class GreplioTeamSmsService
{
    public function __construct(
        private ClientTwilioConnectionService $connections,
    ) {}

    /**
     * @return array{ok:bool, sid?:string, failure?:string}
     */
    public function send(Tenant $tenant, User $user, string $body, ?string $actionUrl): array
    {
        $connection = $this->connections->resolveForTenant($tenant);
        if (! $connection['available']) {
            return ['ok' => false, 'failure' => 'client_twilio_not_configured'];
        }
        $setting = ReviewRequestSendingSetting::query()->find($connection['setting_id']);
        if ($setting !== null && ($setting->metadata['sms_circuit_breaker_until'] ?? null) !== null
            && now()->lt(Carbon::parse($setting->metadata['sms_circuit_breaker_until']))) {
            return ['ok' => false, 'failure' => 'twilio_circuit_breaker'];
        }

        $message = 'Greplio: '.$body;
        if ($actionUrl !== null) {
            $message .= ' Open: '.$actionUrl;
        }
        $response = Http::withBasicAuth($connection['sid'], $connection['token'])
            ->asForm()
            ->post('https://api.twilio.com/2010-04-01/Accounts/'.$connection['sid'].'/Messages.json', [
                'To' => (string) $user->phone_e164,
                'From' => $connection['from'],
                'Body' => mb_substr($message, 0, 320),
            ]);

        if ($response->status() === 401 || $response->status() === 403) {
            $setting?->update(['metadata' => [
                ...($setting->metadata ?? []),
                'sms_circuit_breaker_until' => now()->addMinutes(30)->toDateTimeString(),
            ]]);

            return ['ok' => false, 'failure' => 'twilio_auth_failed'];
        }
        if (! $response->successful()) {
            return ['ok' => false, 'failure' => 'twilio_rejected'];
        }

        return ['ok' => true, 'sid' => (string) $response->json('sid')];
    }
}
