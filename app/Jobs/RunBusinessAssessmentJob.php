<?php

namespace App\Jobs;

use App\Models\BusinessAiState;
use App\Models\Location;
use App\Services\BusinessManager\BusinessAssessmentService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunBusinessAssessmentJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 240;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 1800;

    public function __construct(public int $locationId, public string $trigger = 'scheduled') {}

    public function uniqueId(): string
    {
        return 'business-assessment:'.$this->locationId;
    }

    public function handle(BusinessAssessmentService $assessments): void
    {
        $location = Location::query()->find($this->locationId);

        if ($location === null) {
            return;
        }

        $assessments->run($location, $this->trigger);
    }

    public function failed(Throwable $exception): void
    {
        BusinessAiState::query()
            ->where('location_id', $this->locationId)
            ->update([
                'assessment_status' => 'failed',
                'last_error_category' => 'job_failed',
                'last_error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'next_assessment_at' => now()->addDay(),
            ]);
    }
}
