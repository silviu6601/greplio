<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProspectAuditDraft extends Model
{
    protected $fillable = [
        'uuid',
        'prospect_search_id',
        'anonymous_session_hash',
        'listing_key',
        'place_id',
        'cid',
        'business_name',
        'address',
        'category',
        'status',
        'keywords',
        'geo_area',
        'source_metadata',
        'report_id',
        'error_code',
        'error_message',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'geo_area' => 'array',
            'source_metadata' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function search(): BelongsTo
    {
        return $this->belongsTo(ProspectSearch::class, 'prospect_search_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ProspectReport::class, 'report_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
