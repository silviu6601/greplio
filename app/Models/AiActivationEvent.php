<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiActivationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'ai_brain_feature_id',
        'ai_improvement_proposal_id',
        'ai_knowledge_version_id',
        'ai_brain_prompt_id',
        'actor_id',
        'action',
        'previous_knowledge_version_id',
        'previous_prompt_version_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }
}
