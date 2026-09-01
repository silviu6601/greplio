<?php

namespace App\Models;

use Database\Factories\ReputationSourceLocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReputationSourceLocation extends Model
{
    /** @use HasFactory<ReputationSourceLocationFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'source',
        'external_location_id',
        'external_url',
        'status',
        'last_sync_at',
        'last_success_at',
        'last_error_code',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'not_configured',
    ];

    protected function casts(): array
    {
        return [
            'last_sync_at' => 'datetime',
            'last_success_at' => 'datetime',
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
}
