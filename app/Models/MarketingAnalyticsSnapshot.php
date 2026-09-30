<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingAnalyticsSnapshot extends Model
{
    protected $fillable = [
        'marketing_post_id',
        'platform',
        'window',
        'metrics',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'metrics' => 'array',
            'captured_at' => 'datetime',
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
