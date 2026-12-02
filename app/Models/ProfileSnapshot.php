<?php

namespace App\Models;

use Database\Factories\ProfileSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProfileSnapshot extends Model
{
    /** @use HasFactory<ProfileSnapshotFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'provider',
        'status',
        'identity_match_status',
        'normalized',
        'capability_matrix',
        'provider_metadata',
        'content_hash',
        'captured_at',
        'expires_at',
        'cost_usd',
        'cost_basis',
        'error_code',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'normalized' => 'array',
            'capability_matrix' => 'array',
            'provider_metadata' => 'array',
            'captured_at' => 'datetime',
            'expires_at' => 'datetime',
            'cost_usd' => 'decimal:6',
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
}
