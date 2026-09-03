<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Durable asynchronous image-generation request for one Google Post draft.
 * Stores bounded identifiers/state only — never provider secrets, base64
 * payloads or raw provider responses.
 */
class GooglePostImageGeneration extends Model
{
    use HasFactory;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_GENERATING = 'generating';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SUPERSEDED = 'superseded';

    public const FAILURE_TRANSIENT = 'transient';

    public const FAILURE_PERMANENT = 'permanent';

    public const FAILURE_NETWORK = 'network';

    public const FAILURE_UNKNOWN = 'unknown';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'post_id',
        'request_token',
        'context_fingerprint',
        'status',
        'requested_by_user_id',
        'requested_at',
        'started_at',
        'completed_at',
        'failed_at',
        'failure_category',
        'generated_image_path',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'superseded_at' => 'datetime',
            'requested_by_user_id' => 'integer',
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

    public function post(): BelongsTo
    {
        return $this->belongsTo(LocationSeoSuggestion::class, 'post_id');
    }
}
