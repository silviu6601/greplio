<?php

namespace App\Jobs;

use App\Models\AiEvaluation;
use App\Services\AiBrain\EvaluationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunAiEvaluationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 420;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 1800;

    public function __construct(public int $evaluationId) {}

    public function uniqueId(): string
    {
        return 'ai-evaluation:'.(AiEvaluation::query()->whereKey($this->evaluationId)->value('ai_improvement_proposal_id') ?? $this->evaluationId);
    }

    public function handle(EvaluationService $service): void
    {
        $evaluation = AiEvaluation::query()->findOrFail($this->evaluationId);
        $evaluation->forceFill(['attempt' => max((int) $evaluation->attempt, $this->attempts())])->save();

        try {
            $service->execute($evaluation);
        } catch (Throwable $exception) {
            if ($this->attempts() < $this->tries) {
                $evaluation->refresh()->forceFill([
                    'status' => 'queued',
                    'error_category' => null,
                    'error_message' => null,
                    'started_at' => null,
                    'finished_at' => null,
                ])->save();
            }

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        AiEvaluation::query()
            ->whereKey($this->evaluationId)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'failed',
                'passed' => false,
                'error_category' => 'job_failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'finished_at' => now(),
            ]);
    }
}
