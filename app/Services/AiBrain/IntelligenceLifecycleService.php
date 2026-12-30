<?php

namespace App\Services\AiBrain;

use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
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
        $this->assertOwnerForPrompt($proposal, $actor);

        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $locked = AiImprovementProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['evaluated', 'rolled_back'], true) || $locked->evaluation_status !== 'passed') {
                throw new LogicException('Only evaluated or rolled-back proposals with a passing evaluation can be approved.');
            }

            $locked->knowledgeVersion->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ])->save();

            if ($locked->prompt !== null) {
                $locked->prompt->forceFill([
                    'status' => 'approved',
                    'approved_by' => $actor->getKey(),
                    'approved_at' => now(),
                ])->save();
            }

            $locked->forceFill([
                'status' => 'approved',
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
            ])->save();
            $this->event($locked, $actor, 'approve', $notes);
        });
    }

    public function reject(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $locked = AiImprovementProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['proposed', 'evaluated', 'needs_attention', 'approved'], true)) {
                throw new LogicException('This proposal cannot be rejected from its current state.');
            }

            $locked->knowledgeVersion->forceFill(['status' => 'rejected'])->save();

            if ($locked->prompt !== null) {
                $locked->prompt->forceFill(['status' => 'rejected'])->save();
            }

            $locked->forceFill(['status' => 'rejected', 'rejected_at' => now()])->save();
            $this->event($locked, $actor, 'reject', $notes);
        });
    }

    public function activate(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        $this->assertOwnerForPrompt($proposal, $actor);

        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $locked = AiImprovementProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['approved', 'rolled_back'], true)) {
                throw new LogicException('Only approved or previously active proposals can be activated.');
            }

            if ($locked->evaluation_status !== 'passed' || $locked->knowledgeVersion?->status !== 'approved') {
                throw new LogicException('The proposal knowledge is not approved with a passing evaluation.');
            }

            if ($locked->prompt !== null && $locked->prompt->status !== 'approved') {
                throw new LogicException('The proposal prompt is not approved.');
            }

            $feature = $locked->feature()->lockForUpdate()->firstOrFail();
            $previousKnowledge = $feature->activeKnowledgeVersion();
            $copyOf = data_get($locked->knowledgeVersion->content, 'copy_of');
            if ($copyOf !== null && (int) $copyOf !== (int) $previousKnowledge?->getKey()) {
                throw new LogicException('The active knowledge changed after this proposal was drafted. Create the proposal again.');
            }
            $previousPrompt = $locked->prompt === null
                ? null
                : $feature->prompts()->where('key', $locked->prompt->key)->where('status', 'active')->latest('version')->lockForUpdate()->first();

            $feature->proposals()
                ->where('status', 'active')
                ->whereKeyNot($locked->getKey())
                ->update(['status' => 'superseded']);
            $previousKnowledge?->forceFill([
                'status' => 'superseded',
                'superseded_at' => now(),
            ])->save();
            $previousPrompt?->forceFill([
                'status' => 'superseded',
                'is_active' => false,
            ])->save();

            $locked->knowledgeVersion->forceFill([
                'status' => 'active',
                'activated_at' => now(),
            ])->save();

            if ($locked->prompt !== null) {
                $locked->prompt->forceFill([
                    'status' => 'active',
                    'is_active' => true,
                    'approved_by' => $actor->getKey(),
                    'approved_at' => $locked->prompt->approved_at ?? now(),
                ])->save();
            }

            $locked->forceFill(['status' => 'active', 'activated_at' => now()])->save();
            $this->event(
                $locked,
                $actor,
                'activate',
                $notes,
                $previousKnowledge?->getKey(),
                $previousPrompt?->getKey(),
            );
            $this->assertSingleActive($feature);
        });
    }

    public function rollback(AiImprovementProposal $proposal, User $actor, ?string $notes = null): void
    {
        $this->assertOwnerForPrompt($proposal, $actor);

        DB::transaction(function () use ($proposal, $actor, $notes): void {
            $locked = AiImprovementProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $feature = $locked->feature()->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'active') {
                throw new LogicException('Only the currently active proposal can be rolled back.');
            }

            $currentKnowledge = $feature->activeKnowledgeVersion();
            $currentPrompt = $locked->prompt === null
                ? null
                : $feature->prompts()->where('key', $locked->prompt->key)->where('status', 'active')->latest('version')->lockForUpdate()->first();

            if ($currentKnowledge?->getKey() !== $locked->ai_knowledge_version_id
                || ($locked->prompt !== null && $currentPrompt?->getKey() !== $locked->ai_brain_prompt_id)) {
                throw new LogicException('The active versions no longer match this proposal; rollback is unsafe.');
            }

            $activation = AiActivationEvent::query()
                ->where('ai_brain_feature_id', $locked->ai_brain_feature_id)
                ->where('ai_improvement_proposal_id', $locked->getKey())
                ->where('action', 'activate')
                ->latest('id')
                ->first();

            if ($activation === null) {
                throw new LogicException('This version was not activated here, so there is nothing to restore.');
            }

            // A first activation is rolled back to what there was before: no approved version.
            $previousKnowledge = $activation->previous_knowledge_version_id
                ? AiKnowledgeVersion::query()->findOrFail($activation->previous_knowledge_version_id)
                : null;
            $previousPrompt = $activation->previous_prompt_version_id
                ? AiBrainPrompt::query()->find($activation->previous_prompt_version_id)
                : null;

            $currentKnowledge->forceFill(['status' => 'rolled_back'])->save();
            $currentPrompt?->forceFill(['status' => 'rolled_back', 'is_active' => false])->save();
            $previousKnowledge?->forceFill([
                'status' => 'active',
                'superseded_at' => null,
                'activated_at' => now(),
            ])->save();
            $previousPrompt?->forceFill(['status' => 'active', 'is_active' => true])->save();
            $feature->proposals()
                ->where('ai_knowledge_version_id', $previousKnowledge?->getKey())
                ->first()
                ?->forceFill(['status' => 'active'])
                ->save();
            $locked->forceFill(['status' => 'rolled_back'])->save();
            $this->event(
                $locked,
                $actor,
                'rollback',
                $notes,
                $currentKnowledge->getKey(),
                $currentPrompt?->getKey(),
            );
            $this->assertSingleActive($feature, $previousKnowledge === null ? 0 : 1);
        });
    }

    private function assertSingleActive(AiBrainFeature $feature, int $expected = 1): void
    {
        $conflictingPrompt = $feature->prompts()
            ->where('status', 'active')
            ->where('is_active', true)
            ->get()
            ->groupBy('key')
            ->contains(fn ($versions): bool => $versions->count() > 1);

        if ($feature->knowledgeVersions()->where('status', 'active')->count() !== $expected || $conflictingPrompt) {
            throw new LogicException('The intelligence module has conflicting active versions.');
        }
    }

    /** A prompt change is an AI configuration change: only the owner makes it, on the permitted route. */
    private function assertOwnerForPrompt(AiImprovementProposal $proposal, User $actor): void
    {
        if ($proposal->prompt === null) {
            return;
        }
        $policy = app(AiProviderPolicy::class);
        $policy->assertOwner($actor);
        $versions = [$proposal->prompt, AiBrainPrompt::query()->find(AiActivationEvent::query()->where('ai_improvement_proposal_id', $proposal->getKey())
            ->where('action', 'activate')->latest('id')->value('previous_prompt_version_id'))];
        foreach (array_filter($versions) as $version) {
            [$provider, $model] = app(AiTaskResolver::class)->proposed($version);
            if (! $policy->allows($provider, $model, $version)) {
                throw new LogicException("{$provider}/{$model} needs the owner's approval for this exact version.");
            }
        }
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
            // For a prompt change: previous and proposed configuration and the reason, beside who and when.
            'notes' => $proposal->prompt === null ? $notes : json_encode([
                'policy' => AiProviderPolicy::VERSION, 'task' => $proposal->prompt->key,
                'reason' => $notes ?: $proposal->rationale ?: $proposal->title,
                'previous_prompt_id' => $previousPromptId, 'proposed_prompt_id' => $proposal->prompt->getKey(),
                'proposed' => ['version' => $proposal->prompt->version, 'settings' => $proposal->prompt->model_settings, 'checksum' => $proposal->prompt->checksum],
            ], JSON_UNESCAPED_SLASHES),
        ]);
    }
}
