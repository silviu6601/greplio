<?php

namespace App\Models;

use App\Constants\ReviewSyncStatus;
use Database\Factories\BusinessProfileSyncRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessProfileSyncRun extends Model
{
    /** @use HasFactory<BusinessProfileSyncRunFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'external_location_identity_id',
        'business_profile_snapshot_id',
        'provider_slug',
        'status',
        'started_at',
        'finished_at',
        'error_message',
        'raw_task_id',
        'metadata',
    ];

    protected $attributes = [
        'status' => ReviewSyncStatus::PENDING,
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BusinessProfileSyncRun $syncRun) {
            if ($syncRun->location_id !== null) {
                $syncRun->tenant_id = Location::query()
                    ->whereKey($syncRun->location_id)
                    ->value('tenant_id');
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

    public function externalLocationIdentity(): BelongsTo
    {
        return $this->belongsTo(ExternalLocationIdentity::class);
    }

    public function businessProfileSnapshot(): BelongsTo
    {
        return $this->belongsTo(BusinessProfileSnapshot::class);
    }
}
