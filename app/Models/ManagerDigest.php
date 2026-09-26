<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 42 — one logical digest per tenant, window and material item set.
 */
class ManagerDigest extends Model
{
    protected $fillable = [
        'tenant_id',
        'manager_run_id',
        'period_key',
        'material_fingerprint',
        'needs_you_count',
        'ready_for_you_count',
        'handled_count',
        'body',
        'notification_created',
    ];

    protected function casts(): array
    {
        return [
            'needs_you_count' => 'integer',
            'ready_for_you_count' => 'integer',
            'handled_count' => 'integer',
            'body' => 'array',
            'notification_created' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
