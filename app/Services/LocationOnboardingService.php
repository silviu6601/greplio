<?php

namespace App\Services;

use App\Constants\LocationAccessLevel;
use App\Constants\LocationOnboardingStatus;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LocationOnboardingService
{
    public function __construct(
        private readonly GoogleBusinessConnectionService $googleBusiness,
        private readonly LocationAccessService $locationAccess,
    ) {}

    public function start(User $user, Tenant $tenant): LocationOnboarding
    {
        abort_unless($this->locationAccess->canCreate($user, $tenant), 403);

        $lock = Cache::lock("location-onboarding:{$tenant->getKey()}:{$user->getKey()}", 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'location' => __('Your location setup is already being prepared.'),
            ]);
        }

        try {
            return DB::transaction(function () use ($user, $tenant): LocationOnboarding {
                $onboarding = LocationOnboarding::query()
                    ->whereBelongsTo($tenant)
                    ->whereBelongsTo($user)
                    ->lockForUpdate()
                    ->first();

                if ($onboarding instanceof LocationOnboarding) {
                    return $onboarding;
                }

                return LocationOnboarding::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'user_id' => $user->getKey(),
                    'status' => LocationOnboardingStatus::STARTED->value,
                ]);
            });
        } finally {
            $lock->release();
        }
    }

    public function findForUser(int $id, User $user, Tenant $tenant): LocationOnboarding
    {
        abort_unless($this->locationAccess->canCreate($user, $tenant), 403);

        return LocationOnboarding::query()
            ->whereBelongsTo($tenant)
            ->whereBelongsTo($user)
            ->findOrFail($id);
    }

    /**
     * @return Collection<int, LocationOnboarding>
     */
    public function pendingFor(User $user, Tenant $tenant): Collection
    {
        if (! $this->locationAccess->canCreate($user, $tenant)) {
            return collect();
        }

        return LocationOnboarding::query()
            ->whereBelongsTo($tenant)
            ->whereBelongsTo($user)
            ->latest('updated_at')
            ->get();
    }

    public function connectUrl(LocationOnboarding $onboarding, User $user, string $returnUrl): string
    {
        $this->authorize($onboarding, $user);

        return $this->googleBusiness->connectUrlForOnboarding($onboarding, $returnUrl);
    }

    public function restartProviderConnection(LocationOnboarding $onboarding, User $user): LocationOnboarding
    {
        $this->authorize($onboarding, $user);

        $lock = Cache::lock('location-onboarding-restart:'.$onboarding->getKey(), 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'This location setup is already being updated.');
        }

        try {
            try {
                $this->googleBusiness->deleteRemoteTeam($onboarding);
            } catch (BundleSocialException $exception) {
                $this->googleBusiness->markOnboardingError($onboarding);

                throw $exception;
            }

            $onboarding->forceFill([
                'bundle_team_id' => null,
                'google_account_id' => null,
                'status' => LocationOnboardingStatus::STARTED->value,
            ])->save();

            return $onboarding->refresh();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function channels(LocationOnboarding $onboarding, User $user): array
    {
        $this->authorize($onboarding, $user);

        try {
            return $this->googleBusiness->onboardingChannels($onboarding);
        } catch (BundleSocialException $exception) {
            $this->googleBusiness->markOnboardingError($onboarding);

            throw $exception;
        }
    }

    /**
     * @return array{
     *     external_id: ?string,
     *     channels: array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>,
     *     selected_channel: array{id: string, name: string, address: ?string, avatar_url: ?string}|null
     * }
     */
    public function channelSelection(LocationOnboarding $onboarding, User $user): array
    {
        $this->authorize($onboarding, $user);

        try {
            return $this->googleBusiness->onboardingChannelSelection($onboarding);
        } catch (BundleSocialException $exception) {
            $this->googleBusiness->markOnboardingError($onboarding);

            throw $exception;
        }
    }

    /**
     * @throws ValidationException
     */
    public function complete(LocationOnboarding $onboarding, User $user, string $channelId): Location
    {
        $this->authorize($onboarding, $user);

        if (Location::query()->where('google_location_id', $channelId)->exists()) {
            throw ValidationException::withMessages([
                'location' => __('This Google Business Profile is already connected to a Greplio location.'),
            ]);
        }

        $channel = $this->googleBusiness->selectOnboardingChannel($onboarding, $channelId);

        return $this->completeChannel($onboarding, $user, $channel);
    }

    /**
     * @param  array{id: string, name: string, address: ?string, avatar_url: ?string}  $channel
     */
    public function completeSelected(LocationOnboarding $onboarding, User $user, array $channel): Location
    {
        $this->authorize($onboarding, $user);

        return $this->completeChannel($onboarding, $user, $channel);
    }

    /**
     * @param  array{id: string, name: string, address: ?string, avatar_url: ?string}  $channel
     */
    private function completeChannel(LocationOnboarding $onboarding, User $user, array $channel): Location
    {
        $lock = Cache::lock('google-business-channel:'.$channel['id'], 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'This Google location is already being connected.');
        }

        try {
            return DB::transaction(function () use ($onboarding, $user, $channel): Location {
                $lockedOnboarding = LocationOnboarding::query()
                    ->whereKey($onboarding->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $location = Location::query()->create([
                    'tenant_id' => $lockedOnboarding->tenant_id,
                    'name' => $channel['name'],
                    'bundle_team_id' => $lockedOnboarding->bundle_team_id,
                    'google_account_id' => $lockedOnboarding->google_account_id,
                ]);

                $this->locationAccess->assign($user, $location, LocationAccessLevel::MANAGER);
                $this->googleBusiness->assignChannel(
                    $location,
                    $channel,
                    $lockedOnboarding->google_account_id,
                );

                $lockedOnboarding->delete();

                return $location->refresh();
            });
        } finally {
            $lock->release();
        }
    }

    public function cancel(LocationOnboarding $onboarding, User $user): void
    {
        $this->authorize($onboarding, $user);

        $lock = Cache::lock('location-onboarding:'.$onboarding->getKey(), 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'This location setup is already being updated.');
        }

        try {
            try {
                $this->googleBusiness->deleteRemoteTeam($onboarding);
            } catch (BundleSocialException $exception) {
                $this->googleBusiness->markOnboardingError($onboarding);

                throw $exception;
            }

            $onboarding->delete();
        } finally {
            $lock->release();
        }
    }

    private function authorize(LocationOnboarding $onboarding, User $user): void
    {
        abort_unless(
            $onboarding->user_id === $user->getKey()
            && $onboarding->tenant instanceof Tenant
            && $this->locationAccess->canCreate($user, $onboarding->tenant),
            403,
        );
    }
}
