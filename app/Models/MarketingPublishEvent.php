<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingPublishEvent extends Model
{
    protected $fillable = [
        'marketing_post_id',
        'event_type',
        'dedupe_key',
        'remote_post_id',
        'remote_status',
        'signature_valid',
        'payload',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'signature_valid' => 'boolean',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MarketingPost, $this>
     */
    public function marketingPost(): BelongsTo
    {
        return $this->belongsTo(MarketingPost::class);
    }
}
