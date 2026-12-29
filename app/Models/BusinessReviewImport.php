<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessReviewImport extends Model
{
    /** Statuses the provider still has work to do on; it allows one such import at a time. */
    public const UNFINISHED = ['pending', 'fetching_reviews', 'rate_limited'];

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'provider_import_id',
        'status',
        'requested_count',
        'imported_count',
        'started_at',
        'completed_at',
        'last_polled_at',
        'failure_code',
        'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'requested_count' => 'integer',
            'imported_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_polled_at' => 'datetime',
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

    public function isFinished(): bool
    {
        return in_array($this->status, ['completed', 'failed'], true);
    }
}
