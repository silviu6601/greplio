<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiResearchRun extends Model
{
    protected $fillable = [
        'uuid',
        'ai_brain_feature_id',
        'ai_brain_prompt_id',
        'ai_cost_reservation_id',
        'requested_by',
        'trigger',
        'status',
        'grounded',
        'provider',
        'model',
        'findings',
        'summary',
        'no_change',
        'source_count',
        'search_call_count',
        'input_tokens',
        'output_tokens',
        'estimated_cost',
        'actual_cost',
        'cost_basis',
        'attempt',
        'cost_confirmed_at',
        'error_category',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'grounded' => 'boolean',
            'findings' => 'array',
            'no_change' => 'boolean',
            'source_count' => 'integer',
            'search_call_count' => 'integer',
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

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }

    public function prompt(): BelongsTo
    {
        return $this->belongsTo(AiBrainPrompt::class, 'ai_brain_prompt_id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(AiResearchSource::class);
    }
}
