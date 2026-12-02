<?php

namespace App\Jobs;

use App\Models\BusinessAiState;
use App\Models\ProfileAudit;
use App\Services\ProfileOptimization\ProfileOptimizationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunProfileOptimizationAudit implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 240;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 1800;

    public function __construct(public int $auditId) {}

    public function uniqueId(): string
    {
        return 'profile-optimization-audit:'.$this->auditId;
    }

    public function handle(ProfileOptimizationService $optimization): void
    {
        $audit = ProfileAudit::query()->find($this->auditId);

        if ($audit === null || in_array($audit->status, ['completed', 'cancelled'], true)) {
            return;
        }

        $optimization->run($audit);
    }

    public function failed(Throwable $exception): void
    {
        $audit = ProfileAudit::query()->find($this->auditId);

        if ($audit === null) {
            return;
        }

        $audit->forceFill([
            'status' => 'failed',
            'error_code' => 'job_failed',
            'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            'finished_at' => now(),
        ])->save();
        BusinessAiState::query()
            ->where('location_id', $audit->location_id)
            ->update([
                'profile_audit_status' => 'failed',
                'next_profile_audit_at' => now()->addDay(),
            ]);
    }
}
