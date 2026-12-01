<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiResearchSource extends Model
{
    protected $fillable = [
        'ai_research_run_id',
        'url',
        'title',
        'domain',
        'published_at',
        'retrieved_at',
        'finding',
        'evidence_strength',
        'classification',
        'applicability',
        'limitations',
        'conflicting',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'date',
            'retrieved_at' => 'datetime',
            'conflicting' => 'boolean',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AiResearchRun::class, 'ai_research_run_id');
    }
}
