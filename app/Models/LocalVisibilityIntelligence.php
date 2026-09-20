<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 31A — shadow Local Visibility intelligence for one location.
 *
 * The production page does not read this yet: it stores the vNext analysis
 * (payload + fingerprint + provider metadata) so the strategy can be reviewed
 * safely, unchanged measurement sets never pay twice, and a provider failure
 * keeps the last good analysis.
 */
class LocalVisibilityIntelligence extends Model
{
    protected $table = 'local_visibility_intelligence';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'prompt_version',
        'context_fingerprint',
        'status',
        'provider',
        'model',
        'payload',
        'raw',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'failure_reason',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'raw' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'latency_ms' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
