<?php

namespace App\Models;

use Database\Factories\ProfileAuditFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileAudit extends Model
{
    /** @use HasFactory<ProfileAuditFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'authorized_snapshot_id',
        'public_snapshot_id',
        'status',
        'summary',
        'findings',
        'capability_matrix',
        'limitations',
        'ai_execution_id',
        'ai_cost_reservation_id',
        'prompt_version',
        'knowledge_version',
        'estimated_cost_usd',
        'provider_confirmed_cost_usd',
        'cost_basis',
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
            'capability_matrix' => 'array',
            'limitations' => 'array',
            'prompt_version' => 'integer',
            'knowledge_version' => 'integer',
            'estimated_cost_usd' => 'decimal:6',
            'provider_confirmed_cost_usd' => 'decimal:6',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'retention_expires_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function authorizedSnapshot(): BelongsTo
    {
        return $this->belongsTo(ProfileSnapshot::class, 'authorized_snapshot_id');
    }

    public function publicSnapshot(): BelongsTo
    {
        return $this->belongsTo(ProfileSnapshot::class, 'public_snapshot_id');
    }
}
