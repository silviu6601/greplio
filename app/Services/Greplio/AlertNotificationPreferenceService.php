<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AlertNotificationPreferenceService
{
    /**
     * @return Collection<int, AlertNotificationPreference>
     */
    public function createDefaultInAppPreferences(Tenant $tenant, ?User $user = null): Collection
    {
        return collect(GreplioAlertType::TYPES)
            ->map(fn (string $alertType): AlertNotificationPreference => $this->updatePreference(
                $tenant,
                $user,
                AlertNotificationChannel::IN_APP,
                $alertType,
                true,
            ));
    }

    /**
     * @return Collection<string, AlertNotificationPreference>
     */
    public function getEffectivePreferences(Tenant $tenant, ?User $user = null): Collection
    {
        $preferences = collect();

        foreach (AlertNotificationChannel::CHANNELS as $channel) {
            foreach (GreplioAlertType::TYPES as $alertType) {
                $preferences->put($this->preferenceKey($channel, $alertType), $this->effectivePreference($tenant, $user, $channel, $alertType));
            }
        }

        return $preferences;
    }

    public function shouldNotify(Tenant $tenant, ?User $user, GreplioAlert $alert, string $channel): bool
    {
        if ($alert->tenant_id !== $tenant->id) {
            return false;
        }

        return $this->effectivePreference($tenant, $user, $channel, $alert->alert_type)->enabled;
    }

    public function effectivePreference(Tenant $tenant, ?User $user, string $channel, string $alertType): AlertNotificationPreference
    {
        $this->validateChannelAndType($channel, $alertType);
        $this->ensureUserBelongsToTenant($tenant, $user);

        if ($user !== null) {
            $userPreference = AlertNotificationPreference::query()
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $user->id)
                ->where('channel', $channel)
                ->where('alert_type', $alertType)
                ->first();

            if ($userPreference !== null) {
                return $userPreference;
            }
        }

        $tenantPreference = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('user_id')
            ->where('channel', $channel)
            ->where('alert_type', $alertType)
            ->first();

        if ($tenantPreference !== null) {
            return $tenantPreference;
        }

        return new AlertNotificationPreference([
            'tenant_id' => $tenant->id,
            'user_id' => $user?->id,
            'channel' => $channel,
            'alert_type' => $alertType,
            'enabled' => $channel === AlertNotificationChannel::IN_APP,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function updatePreference(Tenant $tenant, ?User $user, string $channel, string $alertType, bool $enabled, ?string $destination = null, ?array $metadata = null): AlertNotificationPreference
    {
        $this->validateChannelAndType($channel, $alertType);
        $this->ensureUserBelongsToTenant($tenant, $user);

        return AlertNotificationPreference::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'user_id' => $user?->id,
            'channel' => $channel,
            'alert_type' => $alertType,
        ], [
            'enabled' => $enabled,
            'destination' => $destination,
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function safePreferencePayload(AlertNotificationPreference $preference): array
    {
        return [
            'tenant_id' => $preference->tenant_id,
            'user_id' => $preference->user_id,
            'channel' => $preference->channel,
            'alert_type' => $preference->alert_type,
            'enabled' => $preference->enabled,
            'destination' => $this->redactDestination($preference->destination),
            'metadata' => $this->redactMetadata($preference->metadata ?? []),
        ];
    }

    public function redactDestination(?string $destination): ?string
    {
        if ($destination === null || $destination === '') {
            return null;
        }

        return str($destination)->limit(8, '...[redacted]')->toString();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function redactMetadata(array $metadata): array
    {
        foreach ($metadata as $key => $value) {
            if (is_array($value)) {
                $metadata[$key] = $this->redactMetadata($value);

                continue;
            }

            if (is_string($key) && str($key)->contains(['token', 'secret', 'credential', 'phone', 'webhook', 'bot'])) {
                $metadata[$key] = '[redacted]';
            }
        }

        return $metadata;
    }

    private function preferenceKey(string $channel, string $alertType): string
    {
        return $channel.':'.$alertType;
    }

    private function validateChannelAndType(string $channel, string $alertType): void
    {
        if (! in_array($channel, AlertNotificationChannel::CHANNELS, true)) {
            throw ValidationException::withMessages([
                'channel' => __('Unsupported alert notification channel.'),
            ]);
        }

        if (! in_array($alertType, GreplioAlertType::TYPES, true)) {
            throw ValidationException::withMessages([
                'alert_type' => __('Unsupported alert type.'),
            ]);
        }
    }

    private function ensureUserBelongsToTenant(Tenant $tenant, ?User $user): void
    {
        if ($user === null) {
            return;
        }

        if (! $user->canAccessTenant($tenant)) {
            throw ValidationException::withMessages([
                'user_id' => __('The selected user does not belong to this workspace.'),
            ]);
        }
    }
}
