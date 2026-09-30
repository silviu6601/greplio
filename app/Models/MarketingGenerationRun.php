<?php

namespace App\Models;

use App\Constants\MarketingGenerationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingGenerationRun extends Model
{
    protected $fillable = [
        'marketing_post_id',
        'blog_post_id',
        'task',
        'provider',
        'model',
        'status',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'failure_reason',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'latency_ms' => 'integer',
        ];
    }

    public function statusEnum(): MarketingGenerationStatus
    {
        return MarketingGenerationStatus::tryFrom((string) $this->status)
            ?? MarketingGenerationStatus::FAILED;
    }

    /**
     * @return BelongsTo<MarketingPost, $this>
     */
    public function marketingPost(): BelongsTo
    {
        return $this->belongsTo(MarketingPost::class);
    }
}
