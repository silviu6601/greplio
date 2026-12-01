<?php

namespace App\Console\Commands;

use App\Models\AiImprovementProposal;
use App\Models\User;
use App\Services\AiBrain\EvaluationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai-brain:evaluate {proposal : Proposal ID} {--sync : Execute immediately instead of queueing} {--user= : Admin user ID for audit}')]
#[Description('Evaluate one proposed Central AI Brain improvement.')]
class EvaluateAiBrainProposal extends Command
{
    public function handle(EvaluationService $service): int
    {
        $proposal = AiImprovementProposal::query()->findOrFail($this->argument('proposal'));
        $actor = $this->option('user')
            ? User::query()->where('is_admin', true)->findOrFail($this->option('user'))
            : auth()->user();

        if ($actor === null) {
            $this->error('An authenticated admin user is required for evaluation evidence.');

            return self::FAILURE;
        }

        $evaluation = $service->request($proposal, $actor, ! (bool) $this->option('sync'));

        if ($this->option('sync')) {
            $evaluation = $service->execute($evaluation);
        }

        $this->info("Evaluation {$evaluation->id}: {$evaluation->status}");

        return $evaluation->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
