<?php

namespace App\Jobs;

use App\Models\Location;
use App\Services\ContentManager\WeeklyPostDraftService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class GenerateWeeklyPostDraft implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 7200;

    public function __construct(
        public int $locationId,
        public string $periodKey,
        public ?string $occurredAt = null,
        public bool $qa = false,
    ) {}

    public function uniqueId(): string
    {
        return 'weekly-post-draft:'.$this->locationId.':'.$this->periodKey;
    }

    public function handle(WeeklyPostDraftService $weekly): void
    {
        $location = Location::query()->find($this->locationId);

        if (! $location instanceof Location) {
            return;
        }

        $at = $this->occurredAt === null ? null : Carbon::parse($this->occurredAt);
        if (! $weekly->due($location, $at, $this->qa)) {
            return;
        }

        $weekly->run($location, $this->periodKey, $at, $this->qa);
    }
}
