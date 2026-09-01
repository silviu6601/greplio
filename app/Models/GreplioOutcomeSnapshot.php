<?php

namespace App\Models;

use Database\Factories\GreplioOutcomeSnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 17A — append-only periodic outcome snapshot (metrics only, no PII).
 * One row per (tenant, location, signal, period). Never stores raw review
 * text or customer identities.
 */
class GreplioOutcomeSnapshot extends Model
{
    /** @use HasFactory<GreplioOutcomeSnapshotFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'signal_type',
        'signal_key',
        'period_type',
        'period_start',
        'period_end',
        'value',
        'source_fingerprint',
        'observed_at',
    ];

    protected $attributes = [
        'period_type' => 'week',
        'signal_key' => 'all',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'value' => 'array',
            'observed_at' => 'datetime',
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
