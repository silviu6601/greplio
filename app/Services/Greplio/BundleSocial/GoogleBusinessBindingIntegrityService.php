<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Collection;

/**
 * Shared Google Business Profile binding-integrity rule.
 *
 * One exact Google Business Profile / channel may have ONE active verified
 * Greplio Location publishing binding (never two, never across tenants).
 * Every publishing path (Google Posts, review replies, connection health)
 * consults this service; nothing chooses an arbitrary winner on ambiguity.
 */
class GoogleBusinessBindingIntegrityService
{
    public const CONFLICT_MESSAGE = 'This Google Business Profile is connected to another Greplio location. Review the Google connection before publishing.';

    public const CONFLICT_BUSY_MESSAGE = 'This Google Business Profile is being connected right now. Try again.';

    public function __construct(
        private readonly LocationAccessService $locationAccess,
    ) {}

    /**
     * All active verified PRIMARY publishing bindings for an exact channel.
     *
     * @return Collection<int, LocationSocialDestination>
     */
    public function activeVerifiedBindingsForChannel(string $channelId, ?int $excludeBindingId = null): Collection
    {
        $query = LocationSocialDestination::query()
            ->with(['location', 'tenant'])
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->where('provider_channel_id', $channelId)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('status', LocationSocialDestinationStatus::VERIFIED)
            ->whereNotNull('verified_at');

        if ($excludeBindingId !== null) {
            $query->where('id', '!=', $excludeBindingId);
        }

        return $query->get();
    }

    /**
     * Active verified bindings for an exact channel that belong to a DIFFERENT
     * Greplio location than $location.
     *
     * @return Collection<int, LocationSocialDestination>
     */
    public function otherVerifiedBindingsForChannel(string $channelId, int $locationId, ?int $excludeBindingId = null): Collection
    {
        return $this->activeVerifiedBindingsForChannel($channelId, $excludeBindingId)
            ->reject(fn (LocationSocialDestination $binding): bool => $binding->location_id === $locationId)
            ->values();
    }

    /**
     * Fail-closed: throw a customer-safe conflict when the exact Google profile
     * is actively verified for another Greplio location (any tenant).
     */
    public function assertChannelNotVerifiedElsewhere(string $channelId, Location $location, ?int $excludeBindingId = null): void
    {
        if ($this->otherVerifiedBindingsForChannel($channelId, $location->id, $excludeBindingId)->isNotEmpty()) {
            throw new SocialRoutingException(self::CONFLICT_MESSAGE);
        }
    }

    /**
     * Stronger pre-mapping guard: another location may not hold an active
     * MAPPED or VERIFIED row for the exact channel. Historical/conflict
     * (needs_review) and archived rows never block the resolution flow.
     */
    public function assertChannelBindable(string $channelId, Location $location, ?int $excludeBindingId = null): void
    {
        $activeOther = LocationSocialDestination::query()
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->where('provider_channel_id', $channelId)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->whereIn('status', [
                LocationSocialDestinationStatus::MAPPED,
                LocationSocialDestinationStatus::VERIFIED,
            ])
            ->where('location_id', '!=', $location->id)
            ->when($excludeBindingId !== null, fn ($query) => $query->where('id', '!=', $excludeBindingId))
            ->exists();

        if ($activeOther) {
            throw new SocialRoutingException(self::CONFLICT_MESSAGE);
        }
    }

    /**
     * Safe human label for "already connected elsewhere".
     *
     * Same-tenant locations the user may access are named; everything else is
     * a generic message that never leaks tenant names, ids, or private data.
     */
    public function safeBindingLabelFor(LocationSocialDestination $binding, int $viewerTenantId, ?User $user): string
    {
        $otherLocation = $binding->location;
        $sameTenant = $binding->tenant_id === $viewerTenantId;

        if ($otherLocation !== null
            && $sameTenant
            && $user !== null
            && $binding->tenant !== null
            && $this->locationAccess->canAccessLocation($user, $binding->tenant, $otherLocation)) {
            return 'Already connected to '.$otherLocation->name;
        }

        return 'Already connected to another Greplio location.';
    }

    /**
     * The location's current non-archived PRIMARY binding row (verified or not),
     * used to surface "needs attention" states and current-profile display.
     */
    public function latestPrimaryBindingFor(Location $location): ?LocationSocialDestination
    {
        return LocationSocialDestination::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('status', '!=', LocationSocialDestinationStatus::ARCHIVED)
            ->latest('updated_at')
            ->first();
    }
}
