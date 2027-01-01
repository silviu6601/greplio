<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessContentGeneration extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'business_content_item_id',
        'period_key',
        'week_start_date',
        'week_end_date',
        'timezone',
        'status',
        'attempts',
        'topic_snapshot',
        'evidence_snapshot',
        'started_at',
        'completed_at',
        'failed_at',
        'failure_code',
        'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'week_start_date' => 'date',
            'week_end_date' => 'date',
            'attempts' => 'integer',
            'topic_snapshot' => 'array',
            'evidence_snapshot' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(BusinessContentItem::class, 'business_content_item_id');
    }
}
