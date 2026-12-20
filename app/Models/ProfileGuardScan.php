<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileGuardScan extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'snapshot_id',
        'previous_snapshot_id',
        'status',
        'risk_level',
        'summary',
        'findings',
        'resolutions',
        'capability_matrix',
        'source_hash',
        'ai_brain_prompt_id',
        'prompt_version',
        'ai_knowledge_version_id',
        'knowledge_version',
        'ai_execution_id',
        'estimated_cost_usd',
        'error_code',
        'error_message',
        'started_at',
        'finished_at',
        'retention_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'findings' => 'array',
            'resolutions' => 'array',
            'capability_matrix' => 'array',
            'prompt_version' => 'integer',
            'knowledge_version' => 'integer',
            'estimated_cost_usd' => 'decimal:6',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'retention_expires_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(ProfileSnapshot::class);
    }
}
