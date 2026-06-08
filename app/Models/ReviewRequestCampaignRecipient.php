<?php

namespace App\Models;

use App\Constants\ReviewRequestRecipientStatus;
use Database\Factories\ReviewRequestCampaignRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewRequestCampaignRecipient extends Model
{
    /** @use HasFactory<ReviewRequestCampaignRecipientFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'campaign_id',
        'recipient_id',
        'location_id',
        'channel',
        'is_selected',
        'excluded_at',
        'excluded_reason',
        'consent_snapshot',
        'unsubscribed_at',
        'destination_email',
        'destination_phone',
        'status',
        'skip_reason',
        'failure_reason',
        'personalized_subject',
        'personalized_body',
        'sent_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => ReviewRequestRecipientStatus::PENDING,
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'is_selected' => 'boolean',
            'excluded_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'consent_snapshot' => 'array',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRequestCampaignRecipient $campaignRecipient): void {
            if ($campaignRecipient->campaign_id !== null) {
                $campaign = ReviewRequestCampaign::query()->find($campaignRecipient->campaign_id);

                if ($campaign !== null) {
                    $campaignRecipient->tenant_id = $campaign->tenant_id;
                    $campaignRecipient->location_id = $campaign->location_id;
                    $campaignRecipient->channel = $campaign->channel;
                }
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestCampaign::class, 'campaign_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(ReviewRequestRecipient::class, 'recipient_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
