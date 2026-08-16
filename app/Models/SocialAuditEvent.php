<?php

namespace App\Models;

use Database\Factories\SocialAuditEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialAuditEvent extends Model
{
    /** @use HasFactory<SocialAuditEventFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'actor_type',
        'actor_id',
        'event',
        'target_type',
        'target_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
