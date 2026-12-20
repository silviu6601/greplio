<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhotoRequest extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'business_content_item_id',
        'requested_by',
        'request_text',
        'status',
        'expires_at',
        'single_use',
        'storage_path',
        'original_name',
        'mime_type',
        'size_bytes',
        'consent_confirmed_at',
        'source_note',
        'owner_note',
        'approved_by',
        'approved_at',
        'rejected_at',
        'rejected_reason',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'single_use' => 'boolean',
            'size_bytes' => 'integer',
            'consent_confirmed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function contentItem(): BelongsTo
    {
        return $this->belongsTo(BusinessContentItem::class, 'business_content_item_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
