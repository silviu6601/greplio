<?php

namespace App\Models;

use Database\Factories\BusinessFactFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessFact extends Model
{
    /** @use HasFactory<BusinessFactFactory> */
    use HasFactory;

    public const VERIFIED_PROVIDER = 'verified_provider';

    public const CUSTOMER_CONFIRMED = 'customer_confirmed';

    public const PUBLIC_OBSERVATION = 'public_observation';

    public const AI_HYPOTHESIS = 'ai_hypothesis';

    public const UNKNOWN = 'unknown';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'key',
        'version',
        'category',
        'value',
        'source_type',
        'source_reference',
        'source_title',
        'observed_at',
        'confirmed_at',
        'verified_at',
        'fresh_until',
        'retention_expires_at',
        'verification_status',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'value' => 'array',
            'observed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'verified_at' => 'datetime',
            'fresh_until' => 'datetime',
            'retention_expires_at' => 'datetime',
            'superseded_at' => 'datetime',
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

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('superseded_at');
    }
}
