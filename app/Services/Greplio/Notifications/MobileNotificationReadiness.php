<?php

namespace App\Services\Greplio\Notifications;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use Illuminate\Support\Carbon;

/**
 * Step 37C.1 — one canonical truth for customer-visible mobile readiness.
 *
 * Every customer surface (Delivery channels card, Mobile app section, test
 * action) resolves through this service, for an explicit subject, so the page
 * can never show "Ready to connect" and "connected" at the same time.
 *
 *   CONNECTED        a usable mobile destination exists for this person
 *   READY_TO_CONNECT mobile is available but this person has no destination
 *   UNAVAILABLE      the mobile capability itself is not configured
 *
 * ERROR is deliberately not modelled: the product cannot currently prove that an
 * existing destination is unreachable, so it must not claim it.
 */
class MobileNotificationReadiness
{
    public const STATE_CONNECTED = 'connected';

    public const STATE_READY_TO_CONNECT = 'ready_to_connect';

    public const STATE_UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly GreplioNtfyProvisioningService $provisioning,
    ) {}

    /**
     * @return array{state: string, label: string, hint: string|null, can_test: bool, connected_at: string|null}
     */
    public function forUser(Tenant $tenant, ?User $user): array
    {
        if (! $this->provisioning->configured()) {
            return $this->result(self::STATE_UNAVAILABLE, null);
        }

        if ($user === null) {
            return $this->result(self::STATE_READY_TO_CONNECT, null);
        }

        $subscription = $this->provisioning->activeForUser($user);

        $connectedAt = $subscription?->connected_at;

        return $this->result(
            $subscription !== null ? self::STATE_CONNECTED : self::STATE_READY_TO_CONNECT,
            $connectedAt !== null ? Carbon::parse((string) $connectedAt)->toIso8601String() : null,
        );
    }

    public function isConnected(Tenant $tenant, ?User $user): bool
    {
        return $this->forUser($tenant, $user)['state'] === self::STATE_CONNECTED;
    }

    public static function label(string $state): string
    {
        return match ($state) {
            self::STATE_CONNECTED => __('Connected'),
            self::STATE_UNAVAILABLE => __('Not available'),
            default => __('Ready to connect'),
        };
    }

    public static function hint(string $state): ?string
    {
        return match ($state) {
            self::STATE_CONNECTED => __('Important alerts can be sent to this phone.'),
            self::STATE_UNAVAILABLE => __('Ask a workspace admin to finish mobile notification setup.'),
            default => __('Connect the Greplio mobile app below to receive alerts on your phone.'),
        };
    }

    /**
     * @return array{state: string, label: string, hint: string|null, can_test: bool, connected_at: string|null}
     */
    private function result(string $state, ?string $connectedAt): array
    {
        return [
            'state' => $state,
            'label' => self::label($state),
            'hint' => self::hint($state),
            'can_test' => $state === self::STATE_CONNECTED,
            'connected_at' => $connectedAt,
        ];
    }
}
