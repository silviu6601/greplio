<?php

namespace App\Models;

use App\Constants\GreplioNtfyStatus;
use Database\Factories\GreplioNtfySubscriptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GreplioNtfySubscription extends Model
{
    /** @use HasFactory<GreplioNtfySubscriptionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'ntfy_username',
        'topic',
        'topic_hash',
        'status',
        'credential_reference',
        'connected_at',
        'last_tested_at',
        'last_success_at',
        'revoked_at',
    ];

    protected $attributes = [
        'status' => GreplioNtfyStatus::ACTIVE,
    ];

    protected function casts(): array
    {
        return [
            'connected_at' => 'datetime',
            'last_tested_at' => 'datetime',
            'last_success_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', GreplioNtfyStatus::ACTIVE)
            ->whereNull('revoked_at');
    }
}
