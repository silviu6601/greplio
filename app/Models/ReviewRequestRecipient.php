<?php

namespace App\Models;

use App\Constants\ReviewRequestRecipientSource;
use Database\Factories\ReviewRequestRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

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
        'email_opted_out_at',
        'sms_opted_out_at',
        'opt_out_reason',
        'source',
        'consent_source',
        'consented_at',
        'consent_ip',
        'consent_note',
        'unsubscribe_token',
        'gdpr_deleted_at',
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
            'email_opted_out_at' => 'datetime',
            'sms_opted_out_at' => 'datetime',
            'consented_at' => 'datetime',
            'gdpr_deleted_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ReviewRequestRecipient $recipient): void {
            if (! filled($recipient->unsubscribe_token)) {
                $recipient->unsubscribe_token = Str::random(64);
            }
        });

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

    public static function isE164Phone(?string $phone): bool
    {
        return is_string($phone) && preg_match('/^\+[1-9]\d{7,14}$/', $phone) === 1;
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

    public function lastReviewRequestAt(): ?Carbon
    {
        if ($this->relationLoaded('campaignRecipients')) {
            $latest = $this->campaignRecipients
                ->filter(fn (ReviewRequestCampaignRecipient $row): bool => $row->sent_at !== null)
                ->sortByDesc('sent_at')
                ->first();

            if ($latest !== null) {
                return $latest->sent_at;
            }
        }

        return $this->last_sent_at;
    }

    public function isSuppressed(?string $channel = null): bool
    {
        if ($this->opted_out_at !== null) {
            return true;
        }

        return match ($channel) {
            'email' => $this->email_opted_out_at !== null,
            'sms' => $this->sms_opted_out_at !== null,
            default => false,
        };
    }

    public function suppressionReason(): ?string
    {
        return $this->opt_out_reason;
    }
}
