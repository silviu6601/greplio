<?php

namespace App\Jobs;

use App\Models\ProfileGuardScan;
use App\Services\ProfileGuard\ProfileGuardService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunProfileGuardJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public int $scanId, public string $trigger = 'manual') {}

    public function uniqueId(): string
    {
        return 'profile-guard:'.$this->scanId;
    }

    public function handle(ProfileGuardService $guard): void
    {
        $scan = ProfileGuardScan::query()->find($this->scanId);

        if ($scan instanceof ProfileGuardScan) {
            $guard->run($scan);
        }
    }

    public function failed(?Throwable $exception): void
    {
        ProfileGuardScan::query()
            ->whereKey($this->scanId)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'failed',
                'error_code' => 'job_failed',
                'error_message' => mb_substr((string) $exception?->getMessage(), 0, 1000),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
