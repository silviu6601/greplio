<?php

namespace App\Models;

use App\Constants\MarketingPlatform;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MarketingSocialAccount extends Model
{
    protected $fillable = [
        'platform',
        'team_id',
        'remote_id',
        'name',
        'handle',
        'avatar_url',
        'channels',
        'status',
        'publishing_enabled',
        'last_synced_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'publishing_enabled' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function platformEnum(): ?MarketingPlatform
    {
        return MarketingPlatform::fromBundle($this->platform);
    }

    public function platformLabel(): string
    {
        return $this->platformEnum()?->label() ?? (string) $this->platform;
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected';
    }

    /**
     * @param  Builder<MarketingSocialAccount>  $query
     */
    public function scopePublishing(Builder $query): void
    {
        $query->where('publishing_enabled', true)->where('status', 'connected');
    }
}
