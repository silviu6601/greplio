<?php

namespace App\Models;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use Database\Factories\ReviewRequestCampaignFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewRequestCampaign extends Model
{
    /** @use HasFactory<ReviewRequestCampaignFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_request_template_id',
        'review_request_asset_id',
        'name',
        'channel',
        'status',
        'subject',
        'message_body',
        'review_url',
        'review_url_source',
        'total_recipients',
        'eligible_recipients_count',
        'sent_count',
        'skipped_count',
        'failed_count',
        'last_sent_at',
        'scheduled_at',
        'scheduled_timezone',
        'created_by_user_id',
        'sent_by_user_id',
        'metadata',
    ];

    protected $attributes = [
        'channel' => ReviewRequestChannel::EMAIL,
        'status' => ReviewRequestCampaignStatus::DRAFT,
        'total_recipients' => 0,
        'eligible_recipients_count' => 0,
        'sent_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'total_recipients' => 'integer',
            'eligible_recipients_count' => 'integer',
            'sent_count' => 'integer',
            'skipped_count' => 'integer',
            'failed_count' => 'integer',
            'last_sent_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRequestCampaign $campaign): void {
            if ($campaign->location_id !== null) {
                $location = Location::query()->find($campaign->location_id);

                if ($location !== null) {
                    $campaign->tenant_id = $location->tenant_id;
                }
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

    public function template(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestTemplate::class, 'review_request_template_id');
    }

    public function reviewRequestAsset(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestAsset::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaignRecipient::class, 'campaign_id');
    }
}
