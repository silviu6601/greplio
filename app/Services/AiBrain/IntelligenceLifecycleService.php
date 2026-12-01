<?php

namespace App\Services\AiBrain;

use App\Models\AiActivationEvent;
use App\Models\AiBrainPrompt;
use App\Models\AiImprovementProposal;
use App\Models\AiKnowledgeVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class IntelligenceLifecycleService
{
    public function approve(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        if ($proposal->status !== 'evaluated' || $proposal->evaluation_status !== 'passed') {
            throw new LogicException('Only proposals with a passing evaluation can be approved.');
        }

        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $proposal->knowledgeVersion->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ])->save();

            if ($proposal->prompt !== null) {
                $proposal->prompt->forceFill([
                    'status' => 'approved',
                    'approved_by' => $actor->getKey(),
                    'approved_at' => now(),
                ])->save();
            }

            $proposal->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ])->save();
            $this->event($proposal, $actor, 'approve', $notes);
        });
    }

    public function reject(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $proposal->knowledgeVersion->forceFill(['status' => 'rejected'])->save();

            if ($proposal->prompt !== null) {
                $proposal->prompt->forceFill(['status' => 'rejected'])->save();
            }

            $proposal->forceFill(['status' => 'rejected', 'rejected_at' => now()])->save();
            $this->event($proposal, $actor, 'reject', $notes);
        });
    }

    public function activate(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        if (! in_array($proposal->status, ['approved', 'rolled_back'], true)) {
            throw new LogicException('Only approved or previously active proposals can be activated.');
        }

        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $feature = $proposal->feature;
            $previousKnowledge = $feature->activeKnowledgeVersion();
            $previousPrompt = $proposal->prompt === null
                ? null
                : $feature->prompts()->where('key', $proposal->prompt->key)->where('status', 'active')->latest('version')->first();

            $feature->proposals()
                ->where('status', 'active')
                ->whereKeyNot($proposal->getKey())
                ->update(['status' => 'superseded']);
            $previousKnowledge?->forceFill([
                'status' => 'superseded',
                'superseded_at' => now(),
            ])->save();
            $previousPrompt?->forceFill([
                'status' => 'superseded',
                'is_active' => false,
            ])->save();

            $proposal->knowledgeVersion->forceFill([
                'status' => 'active',
                'activated_at' => now(),
            ])->save();

            if ($proposal->prompt !== null) {
                $proposal->prompt->forceFill([
                    'status' => 'active',
                    'is_active' => true,
                    'approved_by' => $actor->getKey(),
                    'approved_at' => $proposal->prompt->approved_at ?? now(),
                ])->save();
            }

            $proposal->forceFill(['status' => 'active', 'activated_at' => now()])->save();
            $this->event(
                $proposal,
                $actor,
                'activate',
                $notes,
                $previousKnowledge?->getKey(),
                $previousPrompt?->getKey(),
            );
        });
    }

    public function rollback(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        $activation = AiActivationEvent::query()
            ->where('ai_brain_feature_id', $proposal->ai_brain_feature_id)
            ->where('action', 'activate')
            ->latest('id')
            ->first();

        if ($activation === null || $activation->previous_knowledge_version_id === null) {
            throw new LogicException('No prior approved knowledge version is available for rollback.');
        }

        DB::transaction(function () use ($proposal, $actor, $notes, $activation): void {
            $currentKnowledge = $proposal->knowledgeVersion;
            $currentPrompt = $proposal->prompt;
            $previousKnowledge = AiKnowledgeVersion::query()->findOrFail($activation->previous_knowledge_version_id);
            $previousPrompt = $activation->previous_prompt_version_id
                ? AiBrainPrompt::query()->find($activation->previous_prompt_version_id)
                : null;

            $currentKnowledge->forceFill(['status' => 'rolled_back'])->save();
            $currentPrompt?->forceFill(['status' => 'rolled_back', 'is_active' => false])->save();
            $previousKnowledge->forceFill([
                'status' => 'active',
                'superseded_at' => null,
                'activated_at' => now(),
            ])->save();
            $previousPrompt?->forceFill(['status' => 'active', 'is_active' => true])->save();
            $proposal->feature->proposals()
                ->where('ai_knowledge_version_id', $previousKnowledge->getKey())
                ->first()
                ?->forceFill(['status' => 'active'])
                ->save();
            $proposal->forceFill(['status' => 'rolled_back'])->save();
            $this->event(
                $proposal,
                $actor,
                'rollback',
                $notes,
                $currentKnowledge->getKey(),
                $currentPrompt?->getKey(),
            );
        });
    }

    private function event(
        AiImprovementProposal $proposal,
        User $actor,
        string $action,
        ?string $notes,
        ?int $previousKnowledgeId = null,
        ?int $previousPromptId = null,
    ): void {
        AiActivationEvent::query()->create([
            'ai_brain_feature_id' => $proposal->ai_brain_feature_id,
            'ai_improvement_proposal_id' => $proposal->getKey(),
            'ai_knowledge_version_id' => $proposal->ai_knowledge_version_id,
            'ai_brain_prompt_id' => $proposal->ai_brain_prompt_id,
            'actor_id' => $actor->getKey(),
            'action' => $action,
            'previous_knowledge_version_id' => $previousKnowledgeId,
            'previous_prompt_version_id' => $previousPromptId,
            'notes' => $notes,
        ]);
    }
}
