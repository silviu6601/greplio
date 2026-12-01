<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AiKnowledgeVersion extends Model
{
    protected $fillable = [
        'ai_brain_feature_id',
        'version',
        'status',
        'title',
        'summary',
        'content',
        'source_references',
        'ai_research_run_id',
        'created_by',
        'approved_by',
        'approved_at',
        'activated_at',
        'superseded_at',
        'checksum',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'content' => 'array',
            'source_references' => 'array',
            'approved_at' => 'datetime',
            'activated_at' => 'datetime',
            'superseded_at' => 'datetime',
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

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if ($version->getOriginal('status') !== 'draft' && $version->isDirty([
                'title',
                'summary',
                'content',
                'source_references',
                'checksum',
            ])) {
                throw new LogicException('Approved knowledge versions are immutable.');
            }
        });
    }
}
