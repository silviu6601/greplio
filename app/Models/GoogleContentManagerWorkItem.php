<?php

namespace App\Models;

use App\Constants\GoogleContentManagerWorkItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Durable Content Manager work memory (Step 3D.1).
 *
 * Prevents the daily scheduler from repeatedly hammering the same failed
 * work item and preserves operational truth for future trust records.
 * Failure summaries are intentionally safe strings only — never secrets,
 * tokens, or raw provider responses.
 */
class GoogleContentManagerWorkItem extends Model
{
    public const WORK_TYPE_CONTENT_PREPARATION = 'content_preparation';

    public const STAGE_CONTENT_DECISION = 'content_decision';

    public const STAGE_COPY_PREPARATION = 'copy_preparation';

    public const STAGE_IMAGE_PREPARATION = 'image_preparation';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'work_type',
        'candidate_type',
        'candidate_id',
        'post_id',
        'stage',
        'status',
        'attempt_count',
        'last_attempt_at',
        'next_attempt_at',
        'failure_class',
        'failure_code',
        'last_error_summary',
        'resolved_at',
        'metadata',
    ];

    protected $attributes = [
        'work_type' => self::WORK_TYPE_CONTENT_PREPARATION,
        'status' => GoogleContentManagerWorkItemStatus::RUNNING,
        'attempt_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (GoogleContentManagerWorkItem $item): void {
            if ($item->location_id !== null) {
                $item->tenant_id = Location::query()
                    ->whereKey($item->location_id)
                    ->value('tenant_id');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(LocationSeoSuggestion::class, 'post_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, GoogleContentManagerWorkItemStatus::openFailureStatuses(), true);
    }
}
