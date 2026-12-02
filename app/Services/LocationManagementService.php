<?php

namespace App\Services;

use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class LocationManagementService
{
    public function __construct(private readonly GoogleBusinessConnectionService $googleBusiness) {}

    public function remove(Location $location): void
    {
        $lock = Cache::lock('location-remove:'.$location->getKey(), 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'This location is already being removed.');
        }

        try {
            $profileLock = Cache::lock('profile-change:'.$location->getKey(), 120);

            if (! $profileLock->block(10)) {
                throw new BundleSocialException(null, 'A profile change is currently running for this location.');
            }

            try {
                if (filled($location->bundle_team_id)) {
                    $this->googleBusiness->deleteRemoteTeam($location);
                }

                DB::transaction(function () use ($location): void {
                    $lockedLocation = Location::query()->whereKey($location->getKey())->lockForUpdate()->first();

                    if ($lockedLocation === null) {
                        return;
                    }

                    $lockedLocation->users()->detach();
                    $lockedLocation->delete();
                });
            } finally {
                $profileLock->release();
            }
        } finally {
            $lock->release();
        }
    }
}
