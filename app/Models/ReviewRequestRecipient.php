<?php

namespace App\Models;

use App\Constants\ReviewRequestRecipientSource;
use Database\Factories\ReviewRequestRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewRequestRecipient extends Model
{
    /** @use HasFactory<ReviewRequestRecipientFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'phone_normalized',
        'channel_preference',
        'email_consent',
        'sms_consent',
        'opted_out_at',
        'opt_out_reason',
        'source',
        'last_sent_at',
        'metadata',
    ];

    protected $attributes = [
        'email_consent' => false,
        'sms_consent' => false,
        'source' => ReviewRequestRecipientSource::MANUAL,
    ];

    protected function casts(): array
    {
        return [
            'email_consent' => 'boolean',
            'sms_consent' => 'boolean',
            'opted_out_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRequestRecipient $recipient): void {
            if (filled($recipient->email)) {
                $recipient->email = mb_strtolower(trim((string) $recipient->email));
            }

            if (filled($recipient->phone)) {
                $recipient->phone_normalized = self::normalizePhone((string) $recipient->phone);
            }

            if ($recipient->location_id !== null) {
                $location = Location::query()->find($recipient->location_id);

                if ($location !== null) {
                    $recipient->tenant_id = $location->tenant_id;
                }
            }
        });
    }

    public static function normalizePhone(string $phone): ?string
    {
        $phone = trim($phone);

        if ($phone === '') {
            return null;
        }

        $hasPlus = str_starts_with($phone, '+');
        $digits = preg_replace('/\D+/', '', $phone) ?: '';

        if ($digits === '') {
            return null;
        }

        return $hasPlus ? '+'.$digits : $digits;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(ReviewRequestCampaignRecipient::class, 'recipient_id');
    }
}
