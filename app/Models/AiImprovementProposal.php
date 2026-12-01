<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiImprovementProposal extends Model
{
    protected $fillable = [
        'ai_brain_feature_id',
        'ai_research_run_id',
        'ai_knowledge_version_id',
        'ai_brain_prompt_id',
        'status',
        'rationale',
        'proposed_changes',
        'evaluation_status',
        'approved_by',
        'approved_at',
        'rejected_at',
        'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'proposed_changes' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }

    public function researchRun(): BelongsTo
    {
        return $this->belongsTo(AiResearchRun::class, 'ai_research_run_id');
    }

    public function knowledgeVersion(): BelongsTo
    {
        return $this->belongsTo(AiKnowledgeVersion::class, 'ai_knowledge_version_id');
    }

    public function prompt(): BelongsTo
    {
        return $this->belongsTo(AiBrainPrompt::class, 'ai_brain_prompt_id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(AiEvaluation::class);
    }
}
