<?php

namespace App\Models;

use App\Services\AiBrain\AiRunContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiExecution extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'ai_brain_feature_id',
        'ai_research_run_id',
        'ai_evaluation_id',
        'ai_brain_prompt_id',
        'ai_knowledge_version_id',
        'ai_cost_reservation_id',
        'operation',
        'provider',
        'model',
        'status',
        'input_summary',
        'output_summary',
        'source_references',
        'duration_ms',
        'input_tokens',
        'output_tokens',
        'estimated_cost',
        'actual_cost',
        'cost_basis',
        'provider_confirmed_cost_usd',
        'attempt',
        'error_category',
        'error_message',
        'retention_expires_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $execution): void {
            $snapshot = app(AiRunContext::class)->snapshot($execution->ai_brain_prompt_id, $execution->provider, $execution->model);
            if ($snapshot !== []) {
                $execution->input_summary = [...(array) $execution->input_summary, 'configuration' => $snapshot];
            }
        });
    }

    protected function casts(): array
    {
        return [
            'input_summary' => 'array',
            'output_summary' => 'array',
            'source_references' => 'array',
            'duration_ms' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'estimated_cost' => 'decimal:6',
            'actual_cost' => 'decimal:6',
            'provider_confirmed_cost_usd' => 'decimal:6',
            'attempt' => 'integer',
            'created_at' => 'datetime',
            'retention_expires_at' => 'datetime',
        ];
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }

    public function prompt(): BelongsTo
    {
        return $this->belongsTo(AiBrainPrompt::class, 'ai_brain_prompt_id');
    }

    public function knowledgeVersion(): BelongsTo
    {
        return $this->belongsTo(AiKnowledgeVersion::class, 'ai_knowledge_version_id');
    }
}
