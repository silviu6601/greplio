<?php

namespace App\Models;

use App\Constants\ReviewReplyApprovalStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewReplyApproval extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_reply_draft_id',
        'requested_by_user_id',
        'approved_by_user_id',
        'rejected_by_user_id',
        'status',
        'mode',
        'suggested_reply_text',
        'final_reply_text',
        'bundle_team_id',
        'bundle_review_id',
        'bundle_response_id',
        'failure_reason',
        'expires_at',
        'approved_at',
        'rejected_at',
        'published_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => ReviewReplyApprovalStatus::PENDING,
        'mode' => 'approval_required',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'published_at' => 'datetime',
            'metadata' => 'array',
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

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(ReviewReplyDraft::class, 'review_reply_draft_id');
    }

    public function isPending(): bool
    {
        return $this->status === ReviewReplyApprovalStatus::PENDING;
    }
}
