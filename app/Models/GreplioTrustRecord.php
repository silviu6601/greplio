<?php

namespace App\Models;

use App\Constants\GreplioTrustActorType;
use Database\Factories\GreplioTrustRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GreplioTrustRecord extends Model
{
    /** @use HasFactory<GreplioTrustRecordFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'correlation_id',
        'source_manager',
        'action_type',
        'risk_class',
        'resource_type',
        'resource_id',
        'event_type',
        'actor_type',
        'actor_id',
        'policy_id',
        'decision_reason',
        'verification_state',
        'outcome_state',
        'limit_state',
        'metadata',
        'occurred_at',
    ];

    protected $attributes = [
        'actor_type' => GreplioTrustActorType::GREPLIO,
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'metadata' => 'array',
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

    public function policy(): BelongsTo
    {
        return $this->belongsTo(GreplioAutonomyPolicy::class, 'policy_id');
    }
}
