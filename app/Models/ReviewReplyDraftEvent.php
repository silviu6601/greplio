<?php

namespace App\Models;

use Database\Factories\ReviewReplyDraftEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewReplyDraftEvent extends Model
{
    /** @use HasFactory<ReviewReplyDraftEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_reply_draft_id',
        'review_id',
        'user_id',
        'event_type',
        'from_status',
        'to_status',
        'message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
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

    public function draft(): BelongsTo
    {
        return $this->belongsTo(ReviewReplyDraft::class, 'review_reply_draft_id');
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
