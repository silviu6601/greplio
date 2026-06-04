<?php

namespace App\Models;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use Database\Factories\AlertNotificationDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertNotificationDelivery extends Model
{
    /** @use HasFactory<AlertNotificationDeliveryFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'greplio_alert_id',
        'channel',
        'status',
        'destination_snapshot',
        'error_message',
        'metadata',
        'sent_at',
        'read_at',
        'dismissed_at',
    ];

    protected $attributes = [
        'channel' => AlertNotificationChannel::IN_APP,
        'status' => AlertNotificationDeliveryStatus::PENDING,
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'sent_at' => 'datetime',
            'read_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (AlertNotificationDelivery $delivery) {
            if ($delivery->greplio_alert_id !== null) {
                $delivery->tenant_id = GreplioAlert::query()
                    ->whereKey($delivery->greplio_alert_id)
                    ->value('tenant_id') ?? $delivery->tenant_id;
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(GreplioAlert::class, 'greplio_alert_id');
    }
}
