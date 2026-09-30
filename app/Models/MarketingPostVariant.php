<?php

namespace App\Models;

use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostVariantStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingPostVariant extends Model
{
    protected $fillable = [
        'marketing_post_id',
        'platform',
        'title',
        'text',
        'description',
        'first_comment',
        'payload_json',
        'status',
        'remote_post_id',
        'remote_url',
        'error',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MarketingPost, $this>
     */
    public function marketingPost(): BelongsTo
    {
        return $this->belongsTo(MarketingPost::class);
    }

    public function statusEnum(): MarketingPostVariantStatus
    {
        return MarketingPostVariantStatus::tryFrom((string) $this->status)
            ?? MarketingPostVariantStatus::DRAFT;
    }

    public function platformEnum(): ?MarketingPlatform
    {
        return MarketingPlatform::fromBundle($this->platform);
    }
}
