<?php

namespace App\Models;

use Database\Factories\ProviderRawPayloadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProviderRawPayload extends Model
{
    /** @use HasFactory<ProviderRawPayloadFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'provider_slug',
        'payload_type',
        'source_type',
        'source_id',
        'external_task_id',
        'external_object_id',
        'payload_hash',
        'payload_json',
        'payload_schema_version',
        'received_at',
        'expires_at',
    ];

    protected $attributes = [
        'payload_schema_version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'payload_schema_version' => 'integer',
            'received_at' => 'datetime',
            'expires_at' => 'datetime',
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
