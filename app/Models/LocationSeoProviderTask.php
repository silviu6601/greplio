<?php

namespace App\Models;

use Database\Factories\LocationSeoProviderTaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationSeoProviderTask extends Model
{
    /** @use HasFactory<LocationSeoProviderTaskFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'provider',
        'source_type',
        'task_id',
        'status',
        'last_checked_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'last_checked_at' => 'datetime',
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
