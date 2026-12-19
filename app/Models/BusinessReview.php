<?php

namespace App\Models;

use Database\Factories\BusinessReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BusinessReview extends Model
{
    /** @use HasFactory<BusinessReviewFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'provider',
        'provider_review_id',
        'external_review_id',
        'social_account_id',
        'rating',
        'text',
        'language',
        'reviewer_display_name',
        'reviewer_profile_photo_url',
        'review_created_at',
        'review_updated_at',
        'owner_reply',
        'owner_reply_updated_at',
        'review_reply_state',
        'content_hash',
        'suggested_reply',
        'suggested_reply_language',
        'suggested_reply_hash',
        'reply_status',
        'approved_reply',
        'approved_reply_hash',
        'approved_by',
        'approved_at',
        'submitted_at',
        'verified_at',
        'provider_request_id',
        'failure_code',
        'failure_message',
        'attention_required',
        'sensitivity',
        'evidence',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'review_created_at' => 'datetime',
            'review_updated_at' => 'datetime',
            'owner_reply_updated_at' => 'datetime',
            'approved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'attention_required' => 'boolean',
            'evidence' => 'array',
            'last_synced_at' => 'datetime',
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

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isUnanswered(): bool
    {
        return blank($this->owner_reply) && ! in_array($this->reply_status, ['submitted', 'verified'], true);
    }

    public function hasExistingOwnerReply(): bool
    {
        return filled($this->owner_reply);
    }
}
