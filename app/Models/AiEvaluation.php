<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiEvaluation extends Model
{
    protected $fillable = [
        'ai_brain_feature_id',
        'ai_improvement_proposal_id',
        'ai_brain_prompt_id',
        'ai_cost_reservation_id',
        'ai_knowledge_version_id',
        'evaluation_spec',
        'status',
        'passed',
        'fixtures',
        'deterministic_results',
        'ai_results',
        'summary',
        'input_tokens',
        'output_tokens',
        'estimated_cost',
        'actual_cost',
        'cost_basis',
        'attempt',
        'cost_confirmed_at',
        'executed_by',
        'error_category',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'passed' => 'boolean',
            'fixtures' => 'array',
            'deterministic_results' => 'array',
            'ai_results' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'estimated_cost' => 'decimal:6',
            'actual_cost' => 'decimal:6',
            'attempt' => 'integer',
            'cost_confirmed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(AiImprovementProposal::class, 'ai_improvement_proposal_id');
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }
}
