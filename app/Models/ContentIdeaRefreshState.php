<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 34B — the internal outcome of the last Content Ideas analysis for one
 * location. Customer-facing pages never read this; it only stops the scheduler
 * from re-deciding an unchanged context and records why nothing is active.
 */
class ContentIdeaRefreshState extends Model
{
    public const STATUS_MONITORING = 'monitoring';

    public const STATUS_REFRESHED = 'refreshed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'status',
        'prompt_version',
        'context_fingerprint',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public static function record(Location $location, string $status, ?string $promptVersion, ?string $fingerprint): self
    {
        return self::query()->updateOrCreate(
            ['location_id' => (int) $location->getKey()],
            [
                'tenant_id' => (int) $location->tenant_id,
                'status' => $status,
                'prompt_version' => $promptVersion,
                'context_fingerprint' => $fingerprint,
                'decided_at' => now(),
            ],
        );
    }
}
