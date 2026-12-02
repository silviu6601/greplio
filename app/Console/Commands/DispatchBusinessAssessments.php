<?php

namespace App\Console\Commands;

use App\Jobs\RunBusinessAssessmentJob;
use App\Models\BusinessAiState;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('business-manager:dispatch-assessments')]
#[Description('Dispatch due Business AI Manager assessments without running paid work in the scheduler.')]
class DispatchBusinessAssessments extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dispatched = 0;
        $staleBefore = now()->subHours(2);

        BusinessAiState::query()
            ->where('status', 'active')
            ->where(function ($query) use ($staleBefore): void {
                $query->where(function ($queued) use ($staleBefore): void {
                    $queued->where('assessment_status', 'queued')
                        ->where('last_job_dispatched_at', '<', $staleBefore);
                })->orWhere(function ($running) use ($staleBefore): void {
                    $running->where('assessment_status', 'running')
                        ->where('last_assessment_started_at', '<', $staleBefore);
                });
            })
            ->update([
                'assessment_status' => 'idle',
                'next_assessment_at' => now(),
                'last_error_category' => 'stale_job_recovered',
                'last_error_message' => 'A queued or running assessment exceeded its recovery window and was safely rescheduled.',
            ]);

        BusinessAiState::query()
            ->where('status', 'active')
            ->whereNotIn('assessment_status', ['queued', 'running'])
            ->where(fn ($query) => $query->whereNull('next_assessment_at')->orWhere('next_assessment_at', '<=', now()))
            ->orderBy('id')
            ->chunkById(100, function ($states) use (&$dispatched): void {
                foreach ($states as $state) {
                    RunBusinessAssessmentJob::dispatch($state->location_id, 'scheduled')->onQueue('ai');
                    $state->forceFill([
                        'assessment_status' => 'queued',
                        'last_job_dispatched_at' => now(),
                        'next_assessment_at' => now()->addHours(6),
                    ])->save();
                    $dispatched++;
                }
            });

        $this->line("Dispatched {$dispatched} business assessment(s).");

        return self::SUCCESS;
    }
}
