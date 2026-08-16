<?php

namespace App\Models;

use App\Constants\SocialWebhookEventStatus;
use Database\Factories\SocialWebhookEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialWebhookEvent extends Model
{
    /** @use HasFactory<SocialWebhookEventFactory> */
    use HasFactory;

    protected $fillable = [
        'dedupe_key',
        'event_type',
        'provider_team_id',
        'provider_object_id',
        'payload',
        'status',
        'received_at',
        'processed_at',
        'error_message',
    ];

    protected $attributes = [
        'status' => SocialWebhookEventStatus::RECEIVED,
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
