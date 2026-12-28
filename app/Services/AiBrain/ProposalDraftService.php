<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiImprovementProposal;
use App\Models\AiKnowledgeVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A change written by a person rather than found by research. It enters the same lifecycle:
 * evaluate, approve, activate, roll back. Creating it activates nothing.
 */
class ProposalDraftService
{
    /** @param  array<string, mixed>  $content */
    public function draft(AiBrainFeature $feature, array $content, ?AiBrainPrompt $prompt, string $rationale, ?User $actor = null): AiImprovementProposal
    {
        return DB::transaction(function () use ($feature, $content, $prompt, $rationale, $actor): AiImprovementProposal {
            $run = $feature->researchRuns()->create([
                'uuid' => (string) Str::uuid(), 'trigger' => 'operator', 'status' => 'completed',
                'summary' => 'Written by an operator. No research was run.', 'requested_by' => $actor?->getKey(),
            ]);
            $knowledge = AiKnowledgeVersion::query()->create([
                'ai_brain_feature_id' => $feature->getKey(), 'ai_research_run_id' => $run->getKey(),
                'version' => (int) $feature->knowledgeVersions()->max('version') + 1, 'status' => 'proposed',
                'title' => (string) ($content['title'] ?? $feature->name), 'summary' => $rationale, 'content' => $content,
                'created_by' => $actor?->getKey(), 'checksum' => hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)),
            ]);

            return $feature->proposals()->create([
                'ai_research_run_id' => $run->getKey(), 'ai_knowledge_version_id' => $knowledge->getKey(), 'ai_brain_prompt_id' => $prompt?->getKey(),
                'status' => 'proposed', 'rationale' => $rationale, 'evaluation_status' => 'not_evaluated',
            ]);
        });
    }
}
