<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessTwinRun extends Model
{
    /** Still waiting on the provider. */
    public const OPEN = ['queued', 'submitting', 'submitted', 'processing', 'retrying'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'completed_at' => 'datetime', 'last_polled_at' => 'datetime', 'next_retry_at' => 'datetime', 'changed' => 'boolean'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
