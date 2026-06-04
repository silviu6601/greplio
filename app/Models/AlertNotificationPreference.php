<?php

namespace App\Models;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use Database\Factories\AlertNotificationPreferenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertNotificationPreference extends Model
{
    /** @use HasFactory<AlertNotificationPreferenceFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'preference_scope_key',
        'channel',
        'alert_type',
        'enabled',
        'destination',
        'metadata',
    ];

    protected $attributes = [
        'channel' => AlertNotificationChannel::IN_APP,
        'alert_type' => GreplioAlertType::CUSTOM,
        'enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (AlertNotificationPreference $preference) {
            $preference->preference_scope_key = $preference->user_id === null
                ? 'tenant'
                : 'user:'.$preference->user_id;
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

    public function getRedactedDestinationAttribute(): ?string
    {
        if ($this->destination === null) {
            return null;
        }

        return str($this->destination)->limit(8, '...[redacted]')->toString();
    }
}
