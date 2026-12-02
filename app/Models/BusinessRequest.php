<?php

namespace App\Models;

use Database\Factories\BusinessRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessRequest extends Model
{
    /** @use HasFactory<BusinessRequestFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'business_growth_plan_id',
        'business_action_id',
        'request_type',
        'status',
        'reason',
        'requested_information',
        'risk_level',
        'dedupe_key',
        'expires_at',
        'completed_at',
        'completed_by',
        'response',
    ];

    protected function casts(): array
    {
        return [
            'requested_information' => 'array',
            'response' => 'array',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(BusinessGrowthPlan::class, 'business_growth_plan_id');
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(BusinessAction::class, 'business_action_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BusinessRequestRecipient::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending'
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
