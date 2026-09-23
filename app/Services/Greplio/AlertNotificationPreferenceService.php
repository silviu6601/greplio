<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\CustomerNotificationCategory;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationPreference;
use App\Models\GreplioAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationPolicyService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AlertNotificationPreferenceService
{
    /** The channels a customer configures per category. */
    public const MATRIX_CHANNELS = [
        AlertNotificationChannel::IN_APP,
        AlertNotificationChannel::EMAIL,
        AlertNotificationChannel::NTFY,
    ];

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

    /**
     * Step 37B — the customer matrix: one row per customer category instead of
     * one row per internal event.
     *
     * @return array<string, array{label: string, description: string, channels: array<string, bool>}>
     */
    public function categoryMatrix(Tenant $tenant, ?User $user = null): array
    {
        $matrix = [];

        foreach (CustomerNotificationCategory::CATEGORIES as $category) {
            $channels = [];

            foreach (self::MATRIX_CHANNELS as $channel) {
                $channels[$channel] = $this->categoryChannelEnabled($tenant, $user, $channel, $category);
            }

            $matrix[$category] = [
                'label' => CustomerNotificationCategory::label($category),
                'description' => CustomerNotificationCategory::description($category),
                'channels' => $channels,
            ];
        }

        return $matrix;
    }

    public function categoryChannelEnabled(Tenant $tenant, ?User $user, string $channel, string $category): bool
    {
        /*
         * Step 37C — the Mobile channel is owned by the canonical customer
         * category (one row per category), exactly like the mobile settings
         * screen. In-app and email stay per event family.
         */
        if ($channel === AlertNotificationChannel::NTFY) {
            $row = $this->storedCategoryRow($tenant, $user, $channel, $category);

            if ($row !== null) {
                return (bool) $row->enabled;
            }

            /* A member without an override follows the workspace default. */
            $workspaceRow = $user === null ? null : $this->storedCategoryRow($tenant, null, $channel, $category);

            if ($workspaceRow !== null) {
                return (bool) $workspaceRow->enabled;
            }

            $engineCategory = array_search($category, CustomerNotificationCategory::NOTIFICATION_CATEGORY_MAP, true);

            return is_string($engineCategory)
                ? app(GreplioNotificationPolicyService::class)->ntfySetupDefault($engineCategory)
                : false;
        }

        foreach (CustomerNotificationCategory::eventsFor($category) as $eventType) {
            if ($this->effectivePreference($tenant, $user, $channel, $eventType)->enabled) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turning a category on or off writes the whole event family, so the
     * customer can never see one underlying problem split across several rules.
     */
    public function setCategoryChannel(Tenant $tenant, ?User $user, string $channel, string $category, bool $enabled): void
    {
        if (! in_array($channel, self::MATRIX_CHANNELS, true)) {
            throw ValidationException::withMessages([
                'channel' => __('Unsupported alert notification channel.'),
            ]);
        }

        if (! in_array($category, CustomerNotificationCategory::CATEGORIES, true)) {
            throw ValidationException::withMessages([
                'category' => __('Unsupported notification category.'),
            ]);
        }

        if ($channel === AlertNotificationChannel::NTFY) {
            AlertNotificationPreference::query()->updateOrCreate([
                'tenant_id' => $tenant->id,
                'user_id' => $user?->id,
                'channel' => $channel,
                'alert_type' => $category,
            ], [
                'enabled' => $enabled,
            ]);

            return;
        }

        foreach (CustomerNotificationCategory::eventsFor($category) as $eventType) {
            $this->updatePreference($tenant, $user, $channel, $eventType, $enabled);
        }
    }

    private function storedCategoryRow(Tenant $tenant, ?User $user, string $channel, string $category): ?AlertNotificationPreference
    {
        return AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->when($user === null, fn ($query) => $query->whereNull('user_id'), fn ($query) => $query->where('user_id', $user->id))
            ->where('channel', $channel)
            ->where('alert_type', $category)
            ->first();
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
                ->whereIn('alert_type', $this->preferenceKeysFor($alertType))
                ->orderByRaw('alert_type = ? desc', [$alertType])
                ->first();

            if ($userPreference !== null) {
                return $userPreference;
            }
        }

        $tenantPreference = AlertNotificationPreference::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('user_id')
            ->where('channel', $channel)
            ->whereIn('alert_type', $this->preferenceKeysFor($alertType))
            ->orderByRaw('alert_type = ? desc', [$alertType])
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

    /**
     * @return array<int, string>
     */
    private function preferenceKeysFor(string $alertType): array
    {
        return array_values(array_unique(array_merge([$alertType], match ($alertType) {
            GreplioAlertType::NEGATIVE_REVIEW_DETECTED => [GreplioAlertType::NEW_LOW_RATING_REVIEW],
            GreplioAlertType::RISKY_REVIEW_DETECTED => [GreplioAlertType::RISKY_REVIEW],
            GreplioAlertType::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED => [GreplioAlertType::UNANSWERED_REVIEW],
            GreplioAlertType::PROFILE_MISSING_WEBSITE,
            GreplioAlertType::PROFILE_MISSING_PHONE,
            GreplioAlertType::PROFILE_MISSING_HOURS,
            GreplioAlertType::PROFILE_LOW_PHOTO_COUNT,
            GreplioAlertType::STALE_BUSINESS_PROFILE,
            GreplioAlertType::BUSINESS_PROFILE_CHANGED,
            GreplioAlertType::BUSINESS_PROFILE_SYNC_FAILED => [GreplioAlertType::PROFILE_ISSUE],
            GreplioAlertType::NO_NEW_REVIEWS_DETECTED => [GreplioAlertType::NO_NEW_REVIEWS],
            GreplioAlertType::MONTHLY_REPORT => [GreplioAlertType::WEEKLY_REPORT],
            GreplioAlertType::RATING_DROP_DETECTED,
            GreplioAlertType::LOW_AVERAGE_RATING,
            GreplioAlertType::LOCATION_SCORE_HIGH_RISK => [GreplioAlertType::LOW_SCORE_DROP],
            default => [],
        })));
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
