<?php

namespace App\Jobs;

use App\Models\Location;
use App\Models\User;
use App\Services\LocationAnalysisService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** What happens after Google is connected: import the profile, then start the first analysis. */
class PrepareConnectedLocation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $locationId, public ?int $userId) {}

    public function uniqueId(): string
    {
        return 'connected-location:'.$this->locationId;
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** A profile that cannot be read must not leave the business without any collection. */
    public function failed(?Throwable $exception): void
    {
        SyncBusinessTwin::dispatch($this->locationId);
    }

    public function handle(GoogleProfileReadService $profiles, LocationAnalysisService $analysis): void
    {
        $location = Location::query()->find($this->locationId);

        if ($location === null || ! $location->isGoogleConnected()) {
            return;
        }

        $profiles->freshSnapshot($location);
        SyncBusinessTwin::dispatch($location->id);
        $user = User::query()->find($this->userId);

        if ($user !== null) {
            $analysis->start($location, $user);
        }
    }
}
