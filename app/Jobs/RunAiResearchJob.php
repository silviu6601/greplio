<?php

namespace App\Jobs;

use App\Models\AiResearchRun;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\ResearchService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunAiResearchJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 540;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 1800;

    public function __construct(public int $researchRunId) {}

    public function uniqueId(): string
    {
        return 'ai-research:'.(AiResearchRun::query()->whereKey($this->researchRunId)->value('ai_brain_feature_id') ?? $this->researchRunId);
    }

    public function handle(ResearchService $service): void
    {
        $run = AiResearchRun::query()->findOrFail($this->researchRunId);
        $run->forceFill(['attempt' => max((int) $run->attempt, $this->attempts())])->save();

        try {
            $service->execute($run);
        } catch (Throwable $exception) {
            if ($exception instanceof AiBrainException && $exception->category === 'insufficient_credit') {
                $this->fail($exception);

                return;
            }

            if ($this->attempts() < $this->tries) {
                $run->refresh()->forceFill([
                    'status' => 'queued',
                    'error_category' => null,
                    'error_message' => null,
                    'started_at' => null,
                    'finished_at' => null,
                ])->save();
                $run->feature?->forceFill(['research_status' => 'idle'])->save();
            }

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        AiResearchRun::query()
            ->whereKey($this->researchRunId)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'failed',
                'error_category' => 'job_failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'finished_at' => now(),
            ]);
    }
}
