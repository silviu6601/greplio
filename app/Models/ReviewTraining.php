<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewTraining extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'training_version',
        'source_fingerprint',
        'language',
        'content',
        'draft_content',
        'compliance_status',
        'compliance_violations',
        'ai_provider',
        'ai_model',
        'prompt_version',
        'generated_at',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'draft_content' => 'array',
            'compliance_violations' => 'array',
            'generated_at' => 'datetime',
            'validated_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function completions(): HasMany
    {
        return $this->hasMany(ReviewTrainingCompletion::class);
    }
}
