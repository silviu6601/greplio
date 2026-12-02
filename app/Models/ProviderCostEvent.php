<?php

namespace App\Models;

use Database\Factories\ProviderCostEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderCostEvent extends Model
{
    /** @use HasFactory<ProviderCostEventFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'provider',
        'operation',
        'cost_type',
        'amount_usd',
        'currency',
        'reference',
        'metadata',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_usd' => 'decimal:6',
            'metadata' => 'array',
            'occurred_at' => 'datetime',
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
